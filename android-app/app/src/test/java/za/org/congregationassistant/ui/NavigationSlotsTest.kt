package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.peopleSlotLabel
import java.time.LocalDate

class NavigationSlotsTest {
    private val everything = AppTab.entries

    @Test
    fun anAdministratorWithEveryScreenGetsFiveGroupedSlots() {
        assertEquals(
            listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.TERRITORIES, NavSlot.PEOPLE, NavSlot.MORE),
            groupedNavigationSlots(everything),
        )
        assertEquals(
            listOf(AppTab.DIRECTORY, AppTab.FAMILIES, AppTab.EMERGENCY),
            NavSlot.PEOPLE.availableTabs(everything),
        )
        assertEquals(
            listOf(
                // Requests to act on lead the list.
                AppTab.REQUESTS,
                AppTab.FIELD_SERVICE,
                AppTab.FIELD_SERVICE_MEETINGS,
                AppTab.PUBLIC_WITNESSING,
                AppTab.MAINTENANCE,
                AppTab.ATTENDANCE,
                AppTab.PUBLIC_TALKS,
                AppTab.HALL_DUTIES,
                AppTab.SHEPHERDING,
                AppTab.SPECIAL_EVENTS,
                AppTab.MESSAGES,
                AppTab.CONNECT,
                AppTab.SETTINGS,
            ),
            NavSlot.MORE.availableTabs(everything),
        )
    }

    @Test
    fun aPublishersBarHasServiceInsteadOfMaps() {
        val publisher = availableTabs(listOf("schedule:read", "assignments:self"))
        assertEquals(
            listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.MORE),
            groupedNavigationSlots(publisher),
        )
        // In the bar, so not a second time under More.
        assertEquals(listOf(AppTab.SETTINGS), NavSlot.MORE.availableTabs(publisher))
        // More is there for a phone with nothing else, too: it also has what is not a screen.
        assertEquals(listOf(NavSlot.MORE), groupedNavigationSlots(emptyList()))
        assertEquals(listOf(NavSlot.MORE), groupedNavigationSlots(listOf(AppTab.SETTINGS)))
    }

    @Test
    fun anAttendantKeepsTheirTabsAndFindsAttendanceUnderMore() {
        val scopes = setOf("schedule:read", "assignments:self", "session:self")
        val bar = listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.MORE)
        val before = availableTabs(scopes)
        assertEquals(bar, groupedNavigationSlots(before))
        assertEquals(listOf(AppTab.SETTINGS), NavSlot.MORE.availableTabs(before))

        // Entering the counts moves nothing: the monthly report stays where it was.
        val attendant = availableTabs(scopes, canViewAttendance = true)
        assertEquals(bar, groupedNavigationSlots(attendant))
        assertEquals(listOf(AppTab.FIELD_SERVICE), NavSlot.SERVICE.availableTabs(attendant))
        assertEquals(listOf(AppTab.ATTENDANCE, AppTab.SETTINGS), NavSlot.MORE.availableTabs(attendant))

        // With a territory of their own the bar holds the most it can: four screens and More.
        val withMaps = availableTabs(scopes, canViewAttendance = true, hasPersonalTerritories = true)
        assertEquals(
            listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.TERRITORIES, NavSlot.MORE),
            groupedNavigationSlots(withMaps),
        )
        assertEquals(listOf(AppTab.ATTENDANCE, AppTab.SETTINGS), NavSlot.MORE.availableTabs(withMaps))
    }

    @Test
    fun attendanceIsUnderMoreForAnElderAndAnAttendantAndForNobodyElse() {
        val scopes = listOf("schedule:read", "assignments:self", "session:self")
        val profile = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.PARTICIPANT,
            scopes = scopes,
            participant = ParticipantIdentity("p-1", "Sam Sound"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
        )
        val neither = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes),
            profile = profile,
            moreOpen = true,
        )
        val attendant = neither.copy(
            profile = profile.copy(attendanceEntry = AttendanceEntryDays(LocalDate.parse("2027-09-20"), LocalDate.parse("2027-10-02"))),
        )
        val elder = neither.copy(profile = profile.copy(canViewAttendance = true))
        val bar = listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.MORE)
        listOf(attendant, elder).forEach { phone ->
            val tabs = phone.tabsFor(scopes)
            assertEquals(bar, groupedNavigationSlots(tabs))
            assertEquals(true, AppTab.ATTENDANCE in NavSlot.MORE.availableTabs(tabs))
            assertEquals(true, AppTab.FIELD_SERVICE in NavSlot.SERVICE.availableTabs(tabs))
            assertEquals(ConnectedSurface.More, phone.activeSurface())
            assertEquals(ConnectedSurface.Tab(AppTab.ATTENDANCE), phone.copy(tab = AppTab.ATTENDANCE, moreOpen = false).activeSurface())
        }
        // The same bar and More, and no Attendance anywhere.
        assertEquals(bar, groupedNavigationSlots(neither.tabsFor(scopes)))
        assertEquals(ConnectedSurface.More, neither.activeSurface())
        assertEquals(false, AppTab.ATTENDANCE in neither.tabsFor(scopes))
    }

    @Test
    fun anApprovedPublisherFindsPublicWitnessingUnderMoreAndTheBarStaysAsItWas() {
        val scopes = setOf("schedule:read", "assignments:self", "session:self")
        val before = availableTabs(scopes)
        val approved = availableTabs(scopes, canUsePublicWitnessing = true)
        assertEquals(listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.MORE), groupedNavigationSlots(approved))
        assertEquals(groupedNavigationSlots(before), groupedNavigationSlots(approved))
        // The monthly report stays where it was.
        assertEquals(listOf(AppTab.FIELD_SERVICE), NavSlot.SERVICE.availableTabs(approved))
        assertEquals(listOf(AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS), NavSlot.MORE.availableTabs(approved))
        assertEquals(true, AppTab.PUBLIC_WITNESSING in NavSlot.MORE.availableTabs(approved))

        // With a territory of their own the bar holds the most it can: four screens and More.
        val withMaps = availableTabs(scopes, hasPersonalTerritories = true, canUsePublicWitnessing = true)
        assertEquals(
            listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.TERRITORIES, NavSlot.MORE),
            groupedNavigationSlots(withMaps),
        )
        assertEquals(listOf(AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS), NavSlot.MORE.availableTabs(withMaps))
    }

    @Test
    fun publicWitnessingChangesNothingInAnAdministratorsBarButItsPlaceUnderMore() {
        val without = everything - AppTab.PUBLIC_WITNESSING
        assertEquals(groupedNavigationSlots(without), groupedNavigationSlots(everything))
        assertEquals(NavSlot.PEOPLE.availableTabs(without), NavSlot.PEOPLE.availableTabs(everything))
        assertEquals(NavSlot.MORE.availableTabs(without), NavSlot.MORE.availableTabs(everything) - AppTab.PUBLIC_WITNESSING)
        assertEquals(true, AppTab.PUBLIC_WITNESSING in NavSlot.MORE.availableTabs(everything))
    }

    /** A publisher's phone as WordPress describes it in GET /me. */
    private fun publishersPhone(change: (DeviceProfile) -> DeviceProfile): AppUiState {
        val scopes = listOf("schedule:read", "assignments:self", "session:self")
        val profile = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.PARTICIPANT,
            scopes = scopes,
            participant = ParticipantIdentity("p-1", "Sam Sound"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
        )
        return AppUiState(session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes), profile = change(profile))
    }

    private fun AppUiState.phoneTabs(): List<AppTab> = tabsFor(effectiveScopes())

    @Test
    fun attendanceAndPublicWitnessingAreBothUnderMoreAndGoWithWhatWordPressSays() {
        val bar = listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.MORE)
        val entry = AttendanceEntryDays(LocalDate.parse("2027-09-20"), LocalDate.parse("2027-10-02"))
        // A hall attendant who enters the counts, and an elder.
        listOf<(DeviceProfile) -> DeviceProfile>(
            { it.copy(attendanceEntry = entry) },
            { it.copy(canViewAttendance = true) },
        ).forEach { seesAttendance ->
            val both = publishersPhone { seesAttendance(it).copy(publicWitnessing = true) }
            assertEquals(bar, groupedNavigationSlots(both.phoneTabs()))
            assertEquals(
                listOf(AppTab.PUBLIC_WITNESSING, AppTab.ATTENDANCE, AppTab.MESSAGES, AppTab.SETTINGS),
                NavSlot.MORE.availableTabs(both.phoneTabs()),
            )
            assertEquals(ConnectedSurface.More, both.copy(moreOpen = true).activeSurface())

            // Territories of their own take the last place in the bar and change nothing under More.
            val withMaps = both.phoneTabs() + AppTab.TERRITORIES
            assertEquals(MAX_NAVIGATION_SLOTS, groupedNavigationSlots(withMaps).size)
            assertEquals(NavSlot.MORE.availableTabs(both.phoneTabs()), NavSlot.MORE.availableTabs(withMaps))

            // Without the approval the page and its place are gone, and Attendance stays.
            val notApproved = publishersPhone(seesAttendance)
            assertEquals(bar, groupedNavigationSlots(notApproved.phoneTabs()))
            assertEquals(
                listOf(AppTab.ATTENDANCE, AppTab.MESSAGES, AppTab.SETTINGS),
                NavSlot.MORE.availableTabs(notApproved.phoneTabs()),
            )
        }
    }

    @Test
    fun everyScreenHasExactlyOnePlaceAndAttendanceAndPublicWitnessingNeverOneInTheBar() {
        val phones = listOf(
            everything,
            everything - AppTab.PUBLIC_WITNESSING,
            listOf(AppTab.SCHEDULE, AppTab.SETTINGS),
            listOf(AppTab.ATTENDANCE, AppTab.SETTINGS),
            listOf(AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS),
            listOf(AppTab.ASSIGNMENTS, AppTab.FIELD_SERVICE, AppTab.ATTENDANCE, AppTab.DIRECTORY, AppTab.EMERGENCY, AppTab.SETTINGS),
            listOf(AppTab.ASSIGNMENTS, AppTab.FIELD_SERVICE, AppTab.DIRECTORY, AppTab.EMERGENCY, AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS),
            listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.TERRITORIES, AppTab.FIELD_SERVICE, AppTab.ATTENDANCE, AppTab.MESSAGES, AppTab.SETTINGS),
            listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.TERRITORIES, AppTab.FIELD_SERVICE, AppTab.ATTENDANCE, AppTab.PUBLIC_WITNESSING, AppTab.SETTINGS),
        )
        phones.forEach { tabs ->
            val bar = groupedNavigationSlots(tabs)
            assertEquals(tabs.sorted(), bar.flatMap { it.availableTabs(tabs) }.sorted())
            assertEquals(true, bar.size <= MAX_NAVIGATION_SLOTS)
            listOf(AppTab.ATTENDANCE, AppTab.PUBLIC_WITNESSING).forEach { tab ->
                assertEquals(false, (bar - NavSlot.MORE).any { tab in it.availableTabs(tabs) })
            }
        }
    }

    @Test
    fun slotsAreOmittedWhenNoScreenInThemIsAvailable() {
        // A Secretary's phone, without territory access: Service has its room.
        val secretary = listOf(
            AppTab.ASSIGNMENTS,
            AppTab.SCHEDULE,
            AppTab.FIELD_SERVICE,
            AppTab.DIRECTORY,
            AppTab.EMERGENCY,
            AppTab.SETTINGS,
        )
        assertEquals(
            listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.SERVICE, NavSlot.PEOPLE, NavSlot.MORE),
            groupedNavigationSlots(secretary),
        )
        // With Maps too there is none, and Field service is a row of More.
        val withMaps = secretary + AppTab.TERRITORIES
        assertEquals(
            listOf(NavSlot.HOME, NavSlot.SCHEDULE, NavSlot.TERRITORIES, NavSlot.PEOPLE, NavSlot.MORE),
            groupedNavigationSlots(withMaps),
        )
        assertEquals(listOf(AppTab.FIELD_SERVICE, AppTab.SETTINGS), NavSlot.MORE.availableTabs(withMaps))
        assertEquals(listOf(AppTab.DIRECTORY), NavSlot.PEOPLE.availableTabs(listOf(AppTab.DIRECTORY)))
    }

    @Test
    fun noPhoneHasMoreThanFiveSlotsAndEveryScreenIsBehindExactlyOne() {
        // Every set of the screens that have a slot of their own, with and without those under More.
        val own = listOf(
            AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.TERRITORIES, AppTab.DIRECTORY, AppTab.EMERGENCY,
        )
        (0 until (1 shl own.size)).forEach { set ->
            val screens = own.filterIndexed { index, _ -> set and (1 shl index) != 0 }
            listOf(screens + AppTab.SETTINGS, screens + (AppTab.entries - own.toSet())).forEach { tabs ->
                val slots = groupedNavigationSlots(tabs)
                assertEquals("$tabs", true, slots.size <= MAX_NAVIGATION_SLOTS)
                assertEquals("$tabs", NavSlot.MORE, slots.last())
                assertEquals("$tabs", tabs.toSet(), slots.flatMap { it.availableTabs(tabs) }.toSet())
                assertEquals("$tabs", tabs.size, slots.sumOf { it.availableTabs(tabs).size })
            }
        }
    }

    @Test
    fun attendanceAppearsOnlyForPhonesThatMayReadIt() {
        val recorder = setOf("schedule:read", "field-service:read", "attendance:read", "attendance:write")
        assertEquals(true, AppTab.ATTENDANCE in availableTabs(recorder))
        assertEquals(false, AppTab.ATTENDANCE in availableTabs(recorder - "attendance:read"))
        // The write scope alone does not show the screen: there would be nothing to read.
        assertEquals(false, AppTab.ATTENDANCE in availableTabs(setOf("attendance:write")))
        // Active elders in participant or territory-only mode receive Attendance from /me.
        val participant = setOf("schedule:read", "assignments:self")
        assertEquals(true, AppTab.ATTENDANCE in availableTabs(participant, canViewAttendance = true))
        assertEquals(false, AppTab.ATTENDANCE in availableTabs(participant, canViewAttendance = false))
    }

    @Test
    fun everyScreenBelongsToExactlyOneSlot() {
        AppTab.entries.forEach { tab ->
            val slots = groupedNavigationSlots(everything).filter { tab in it.availableTabs(everything) }
            assertEquals(1, slots.size)
            assertEquals(true, tab in slots.single().tabs)
        }
    }

    @Test
    fun peopleNamesOnlyTheScreensThisPhoneHas() {
        assertEquals("People: directory, families and emergency info", peopleSlotLabel(NavSlot.PEOPLE.availableTabs(everything)))
        assertEquals("People: directory and emergency info", peopleSlotLabel(listOf(AppTab.DIRECTORY, AppTab.EMERGENCY)))
        assertEquals("People: directory", peopleSlotLabel(listOf(AppTab.DIRECTORY)))
    }

    @Test
    fun familiesAppearsOnlyWhenWordPressSaysThisAccountMayManageThem() {
        val overseer = setOf("schedule:read", "participants:read", "emergency:read")
        // Emergency info also shows who may only view it: that account has nothing to do on Families.
        assertEquals(listOf(AppTab.DIRECTORY, AppTab.EMERGENCY), NavSlot.PEOPLE.availableTabs(availableTabs(overseer)))
        assertEquals(
            listOf(AppTab.DIRECTORY, AppTab.FAMILIES, AppTab.EMERGENCY),
            NavSlot.PEOPLE.availableTabs(availableTabs(overseer, canManageFamilies = true)),
        )
        // Never without the scope its routes need.
        assertEquals(false, AppTab.FAMILIES in availableTabs(setOf("schedule:read", "participants:read"), canManageFamilies = true))
    }

    @Test
    fun hallCleaningAppearsOnlyWhenWordPressSaysThisPhoneMayPlanIt() {
        val participant = setOf("schedule:read", "assignments:self")
        assertEquals(true, AppTab.HALL_DUTIES in availableTabs(participant, canPlanHallDuties = true))
        assertEquals(false, AppTab.HALL_DUTIES in availableTabs(participant))
        // A territory-only phone may plan it too: the right comes from WordPress, not a scope.
        assertEquals(true, AppTab.HALL_DUTIES in availableTabs(setOf("session:self", "territories:cards:read"), canPlanHallDuties = true))
        assertEquals(AppTab.SETTINGS, availableTabs(participant, canPlanHallDuties = true).last())
    }

    @Test
    fun onlyAdministratorPhonesThatSeeTheScheduleListPublicTalks() {
        val schedule = setOf("schedule:read", "assignments:self")
        assertEquals(true, AppTab.PUBLIC_TALKS in availableTabs(schedule, administrator = true))
        assertEquals(false, AppTab.PUBLIC_TALKS in availableTabs(schedule, administrator = false))
        assertEquals(false, AppTab.PUBLIC_TALKS in availableTabs(setOf("territories:cards:read"), administrator = true))
        assertEquals(AppTab.SETTINGS, availableTabs(schedule, administrator = true).last())
    }

    @Test
    fun aScreenOpenedFromMoreGoesBackToTheMoreList() {
        AppTab.entries.filter { it in NavSlot.MORE.tabs }.forEach { tab ->
            assertEquals(
                ConnectedBack.MORE_LIST,
                connectedBack(moreOpen = false, openedFromMore = true, tab = tab, startTab = AppTab.ASSIGNMENTS),
            )
        }
    }

    @Test
    fun theMoreListGoesBackToTheStartScreen() {
        // Whichever screen More was opened over, and whether or not that screen came from More.
        listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE).forEach { beneath ->
            listOf(false, true).forEach { openedFromMore ->
                assertEquals(
                    ConnectedBack.START_SCREEN,
                    connectedBack(moreOpen = true, openedFromMore = openedFromMore, tab = beneath, startTab = AppTab.ASSIGNMENTS),
                )
            }
        }
    }

    @Test
    fun theScheduleOpenedFromACardGoesBackToThatCardsScreen() {
        listOf(AppTab.ASSIGNMENTS, AppTab.PUBLIC_TALKS).forEach { opener ->
            assertEquals(
                ConnectedBack.OPENING_SCREEN,
                connectedBack(
                    moreOpen = false,
                    openedFromMore = false,
                    tab = AppTab.SCHEDULE,
                    startTab = AppTab.ASSIGNMENTS,
                    openedFrom = opener,
                ),
            )
        }
        // The More list still closes first if it was opened over the schedule.
        assertEquals(
            ConnectedBack.START_SCREEN,
            connectedBack(moreOpen = true, openedFromMore = false, tab = AppTab.SCHEDULE, startTab = AppTab.ASSIGNMENTS, openedFrom = AppTab.PUBLIC_TALKS),
        )
        // A stale opener that is the screen itself is ignored.
        assertNull(
            connectedBack(moreOpen = false, openedFromMore = false, tab = AppTab.ASSIGNMENTS, startTab = AppTab.ASSIGNMENTS, openedFrom = AppTab.ASSIGNMENTS),
        )
    }

    @Test
    fun aTrailTakesTheScreensOpenedFromEachOtherBackOneAtATime() {
        val tabs = AppTab.entries.toList()
        val requests = ScreenTrail().opening(AppTab.REQUESTS, from = AppTab.ASSIGNMENTS)
        assertEquals(AppTab.ASSIGNMENTS, requests.openerOf(AppTab.REQUESTS, tabs))
        assertFalse(requests.fromMore(AppTab.REQUESTS, tabs))
        // A request opens the schedule: back is Requests, and then still the Overview.
        val schedule = requests.opening(AppTab.SCHEDULE, from = AppTab.REQUESTS)
        assertEquals(AppTab.REQUESTS, schedule.openerOf(AppTab.SCHEDULE, tabs))
        assertEquals(requests, schedule.back())
        assertEquals(ScreenTrail(), schedule.back().back())
        // Kept as the phone turns.
        assertEquals(schedule, ScreenTrail.restored(schedule.saved()))
    }

    @Test
    fun aTrailFromMoreStartsAnewAndEndsAtTheList() {
        val tabs = AppTab.entries.toList()
        val fromOverview = ScreenTrail().opening(AppTab.REQUESTS, from = AppTab.ASSIGNMENTS)
        val talks = fromOverview.opening(AppTab.PUBLIC_TALKS, from = null)
        assertEquals(ScreenTrail().opening(AppTab.PUBLIC_TALKS, from = null), talks)
        assertTrue(talks.fromMore(AppTab.PUBLIC_TALKS, tabs))
        assertNull(talks.openerOf(AppTab.PUBLIC_TALKS, tabs))
        val schedule = talks.opening(AppTab.SCHEDULE, from = AppTab.PUBLIC_TALKS)
        assertEquals(AppTab.PUBLIC_TALKS, schedule.openerOf(AppTab.SCHEDULE, tabs))
        assertTrue(schedule.back().fromMore(AppTab.PUBLIC_TALKS, tabs))
        assertEquals(schedule, ScreenTrail.restored(schedule.saved()))
        // Field service got a place in the bar meanwhile, so it is no row of More to go back to.
        val service = ScreenTrail().opening(AppTab.FIELD_SERVICE, from = null)
        assertTrue(service.fromMore(AppTab.FIELD_SERVICE, tabs))
        val inTheBar = listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE)
        assertFalse(service.fromMore(AppTab.FIELD_SERVICE, inTheBar))
        // My report is a row of More also then, so back goes to the list; also after a restore.
        val myReport = fromOverview.openingByOwnRow(AppTab.FIELD_SERVICE)
        assertTrue(myReport.fromMore(AppTab.FIELD_SERVICE, inTheBar))
        assertFalse(myReport.fromMore(AppTab.SCHEDULE, inTheBar))
        assertNull(myReport.openerOf(AppTab.FIELD_SERVICE, inTheBar))
        assertEquals(myReport, ScreenTrail.restored(myReport.saved()))
    }

    @Test
    fun aTrailSaysNothingAboutAScreenReachedAnotherWayOrAnOpenerThatIsGone() {
        val tabs = AppTab.entries.toList()
        val requests = ScreenTrail().opening(AppTab.REQUESTS, from = AppTab.ASSIGNMENTS)
        // A tapped notification showed Field service meanwhile.
        assertFalse(requests.leadsTo(AppTab.FIELD_SERVICE))
        assertNull(requests.openerOf(AppTab.FIELD_SERVICE, tabs))
        assertEquals(
            ScreenTrail().opening(AppTab.SCHEDULE, from = AppTab.FIELD_SERVICE),
            requests.opening(AppTab.SCHEDULE, from = AppTab.FIELD_SERVICE),
        )
        // This phone lost the screen the row stood on.
        assertNull(requests.openerOf(AppTab.REQUESTS, tabs - AppTab.ASSIGNMENTS))
    }

    @Test
    fun otherScreensGoBackToTheStartScreenAndOnlyTheStartScreenLeavesTheApp() {
        listOf(AppTab.SCHEDULE, AppTab.TERRITORIES, AppTab.DIRECTORY, AppTab.EMERGENCY, AppTab.FIELD_SERVICE).forEach { tab ->
            assertEquals(
                ConnectedBack.START_SCREEN,
                connectedBack(moreOpen = false, openedFromMore = false, tab = tab, startTab = AppTab.ASSIGNMENTS),
            )
        }
        assertNull(connectedBack(moreOpen = false, openedFromMore = false, tab = AppTab.ASSIGNMENTS, startTab = AppTab.ASSIGNMENTS))
        // A phone whose first screen is not the Overview (a territory-only Group Overseer, say).
        assertNull(connectedBack(moreOpen = false, openedFromMore = false, tab = AppTab.TERRITORIES, startTab = AppTab.TERRITORIES))
        assertEquals(
            ConnectedBack.START_SCREEN,
            connectedBack(moreOpen = false, openedFromMore = false, tab = AppTab.SETTINGS, startTab = AppTab.TERRITORIES),
        )
    }

    @Test
    fun connectIsListedUnderMoreForConnectLinksOrAppConnections() {
        val admin = setOf("schedule:read", "participants:read")
        assertEquals(false, AppTab.CONNECT in availableTabs(admin, administrator = true))
        assertEquals(true, AppTab.CONNECT in availableTabs(admin, administrator = true, canManageConnectLinks = true))
        // Every administrator phone lists its account's app connections there.
        assertEquals(true, AppTab.CONNECT in availableTabs(admin, administrator = true, canManageConnections = true))
        // A territory-only Group Overseer's phone too: no schedule scope is needed.
        assertEquals(
            true,
            AppTab.CONNECT in availableTabs(setOf("session:self", "territories:cards:read"), administrator = true, canManageConnections = true),
        )
        assertEquals(true, AppTab.CONNECT in NavSlot.MORE.availableTabs(everything))
        // Settings stays last, after the screens that are there only for some phones.
        assertEquals(AppTab.SETTINGS, availableTabs(admin, canManageConnectLinks = true).last())
    }

    @Test
    fun requestsAreListedUnderMoreOnlyWhenWordPressSendsThePhoneNotices() {
        val admin = setOf("schedule:read", "schedule:swap")
        assertEquals(false, AppTab.REQUESTS in availableTabs(admin, administrator = true))
        assertEquals(true, AppTab.REQUESTS in availableTabs(admin, administrator = true, canSeeRequests = true))
        assertEquals(true, AppTab.REQUESTS in NavSlot.MORE.availableTabs(everything))
        assertEquals(AppTab.SETTINGS, availableTabs(admin, administrator = true, canSeeRequests = true).last())
        // The notices come with the schedule only to administrator phones whose account schedules a kind of part.
        val session = AppSession("device-1", za.org.congregationassistant.data.DeviceMode.ADMIN, admin.toList())
        val schedule = za.org.congregationassistant.data.Schedule("2030-01-01", "2030-01-31", emptyList(), emptyList(), emptyList())
        assertEquals(false, AppUiState(session = session, schedule = schedule).canSeeRequests())
        assertEquals(true, AppUiState(session = session, schedule = schedule.copy(publisherNotices = emptyList())).canSeeRequests())
        assertEquals(true, AppTab.REQUESTS in AppUiState(session = session, schedule = schedule.copy(publisherNotices = emptyList())).tabsFor(admin))
        // A participant phone never, whatever its schedule holds.
        val participant = AppSession("device-1", za.org.congregationassistant.data.DeviceMode.PARTICIPANT, listOf("schedule:read"))
        assertEquals(false, AppUiState(session = participant, schedule = schedule.copy(publisherNotices = emptyList())).canSeeRequests())
    }

    @Test
    fun meetingsForFieldServiceAndShepherdingAppearOnlyWhenWordPressSaysSo() {
        val admin = setOf("schedule:read", "field-service:read", "field-service:write")
        assertEquals(false, AppTab.FIELD_SERVICE_MEETINGS in availableTabs(admin, administrator = true))
        assertEquals(true, AppTab.FIELD_SERVICE_MEETINGS in availableTabs(admin, administrator = true, canManageFieldServiceMeetings = true))
        assertEquals(false, AppTab.SHEPHERDING in availableTabs(admin, administrator = true))
        assertEquals(true, AppTab.SHEPHERDING in availableTabs(admin, administrator = true, canManageShepherding = true))
        assertEquals(true, AppTab.FIELD_SERVICE_MEETINGS in NavSlot.MORE.availableTabs(everything))
        assertEquals(true, AppTab.SHEPHERDING in NavSlot.MORE.availableTabs(everything))
        assertEquals(AppTab.SETTINGS, availableTabs(admin, canManageFieldServiceMeetings = true, canManageShepherding = true).last())
        // The flags come with the schedule, and only an administrator phone acts on them.
        val schedule = za.org.congregationassistant.data.Schedule("2030-01-01", "2030-01-31", emptyList(), emptyList(), emptyList())
            .copy(canManageFieldServiceMeetings = true, canManageShepherding = true)
        val adminSession = AppSession("device-1", za.org.congregationassistant.data.DeviceMode.ADMIN, admin.toList())
        val adminTabs = AppUiState(session = adminSession, schedule = schedule).tabsFor(admin)
        assertEquals(true, AppTab.FIELD_SERVICE_MEETINGS in adminTabs)
        assertEquals(true, AppTab.SHEPHERDING in adminTabs)
        val withoutFlags = AppUiState(session = adminSession, schedule = schedule.copy(canManageFieldServiceMeetings = false, canManageShepherding = false))
        assertEquals(false, AppTab.FIELD_SERVICE_MEETINGS in withoutFlags.tabsFor(admin))
        assertEquals(false, AppTab.SHEPHERDING in withoutFlags.tabsFor(admin))
        val participant = AppSession("device-1", za.org.congregationassistant.data.DeviceMode.PARTICIPANT, listOf("schedule:read"))
        val participantTabs = AppUiState(session = participant, schedule = schedule).tabsFor(setOf("schedule:read"))
        assertEquals(false, AppTab.FIELD_SERVICE_MEETINGS in participantTabs)
        assertEquals(false, AppTab.SHEPHERDING in participantTabs)
        // Active elders in participant mode get Shepherding (and More when paired with Attendance + Reports).
        val elderSession = AppSession(
            "device-elder",
            za.org.congregationassistant.data.DeviceMode.PARTICIPANT,
            listOf("session:self", "assignments:self"),
        )
        val elderProfile = za.org.congregationassistant.data.DeviceProfile(
            deviceId = "device-elder",
            mode = za.org.congregationassistant.data.DeviceMode.PARTICIPANT,
            scopes = elderSession.scopes,
            participant = za.org.congregationassistant.data.ParticipantIdentity("p-1", "Carl Elder"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-02-01 00:00:00",
            canViewAttendance = true,
            canManageShepherding = true,
        )
        val elderTabs = AppUiState(session = elderSession, profile = elderProfile, schedule = schedule).tabsFor(elderSession.scopes)
        assertEquals(true, AppTab.ATTENDANCE in elderTabs)
        assertEquals(true, AppTab.SHEPHERDING in elderTabs)
        val elderWithScheduleTabs = AppUiState(session = elderSession, profile = elderProfile, schedule = schedule)
            .tabsFor(elderSession.scopes + "schedule:read")
        val elderSlots = groupedNavigationSlots(elderWithScheduleTabs)
        assertEquals(true, NavSlot.MORE in elderSlots)
        assertEquals(true, AppTab.SHEPHERDING in NavSlot.MORE.availableTabs(elderWithScheduleTabs))
    }

    @Test
    fun resolveConnectedSurfaceKeepsInboxMoreAndTabsMutuallyExclusive() {
        assertEquals(
            ConnectedSurface.Tab(AppTab.DIRECTORY),
            resolveConnectedSurface(tab = AppTab.DIRECTORY, inboxOpen = false, moreOpen = false),
        )
        assertEquals(
            ConnectedSurface.More,
            resolveConnectedSurface(tab = AppTab.DIRECTORY, inboxOpen = false, moreOpen = true),
        )
        assertEquals(
            ConnectedSurface.Inbox,
            resolveConnectedSurface(tab = AppTab.DIRECTORY, inboxOpen = true, moreOpen = false),
        )
        // Even if both flags were ever set, only one surface resolves (Inbox).
        assertEquals(
            ConnectedSurface.Inbox,
            resolveConnectedSurface(tab = AppTab.DIRECTORY, inboxOpen = true, moreOpen = true),
        )
        val state = AppUiState(
            session = AppSession(
                deviceId = "device-1",
                mode = za.org.congregationassistant.data.DeviceMode.PARTICIPANT,
                scopes = listOf("schedule:read", "assignments:self", "territories:cards:read", "participants:read", "emergency:read"),
            ),
            tab = AppTab.EMERGENCY,
            moreOpen = true,
        )
        assertEquals(ConnectedSurface.More, state.activeSurface())
        assertEquals(ConnectedSurface.Inbox, state.copy(inboxOpen = true, moreOpen = false).activeSurface())
    }

    @Test
    fun everyPhoneHasMoreAndOnlyAPublishersOwnPhoneHasAnInbox() {
        fun phone(mode: za.org.congregationassistant.data.DeviceMode, vararg scopes: String) = AppUiState(
            session = AppSession(deviceId = "device-1", mode = mode, scopes = scopes.toList()),
            tab = AppTab.SCHEDULE,
        )
        // An administrator linked to nobody has an Overview; the Inbox is a publisher's own.
        val unlinked = phone(za.org.congregationassistant.data.DeviceMode.ADMIN, "schedule:read")
        assertEquals(true, AppTab.ASSIGNMENTS in unlinked.tabsFor(unlinked.effectiveScopes()))
        assertEquals(ConnectedSurface.Tab(AppTab.SCHEDULE), unlinked.copy(inboxOpen = true).activeSurface())
        assertEquals(ConnectedSurface.More, unlinked.copy(moreOpen = true).activeSurface())
        // However few screens a phone has.
        val territoryOnly = phone(za.org.congregationassistant.data.DeviceMode.ADMIN, "territories:cards:read")
        assertEquals(ConnectedSurface.More, territoryOnly.copy(moreOpen = true).activeSurface())
    }

    @Test
    fun unifiedConnectedBackHandlesInboxMoreAndTabsCleanly() {
        assertEquals(
            ConnectedBack.CLOSE_INBOX,
            connectedBack(
                surface = ConnectedSurface.Inbox,
                openedFromMore = true,
                startTab = AppTab.ASSIGNMENTS,
                openedFrom = AppTab.PUBLIC_TALKS,
            ),
        )
        assertEquals(
            ConnectedBack.START_SCREEN,
            connectedBack(
                surface = ConnectedSurface.More,
                openedFromMore = false,
                startTab = AppTab.ASSIGNMENTS,
            ),
        )
        assertEquals(
            ConnectedBack.MORE_LIST,
            connectedBack(
                surface = ConnectedSurface.Tab(AppTab.FIELD_SERVICE),
                openedFromMore = true,
                startTab = AppTab.ASSIGNMENTS,
            ),
        )
        assertEquals(
            ConnectedBack.OPENING_SCREEN,
            connectedBack(
                surface = ConnectedSurface.Tab(AppTab.SCHEDULE),
                openedFromMore = false,
                startTab = AppTab.ASSIGNMENTS,
                openedFrom = AppTab.ASSIGNMENTS,
            ),
        )
        assertNull(
            connectedBack(
                surface = ConnectedSurface.Tab(AppTab.ASSIGNMENTS),
                openedFromMore = false,
                startTab = AppTab.ASSIGNMENTS,
            ),
        )
    }

    @Test
    fun connectedSurfaceHeaderTitleAndRefreshDescriptionMatchActiveSurface() {
        assertEquals("Inbox", za.org.congregationassistant.connectedSurfaceTitle(ConnectedSurface.Inbox))
        assertEquals("More", za.org.congregationassistant.connectedSurfaceTitle(ConnectedSurface.More))
        assertEquals(
            "Emergency info",
            za.org.congregationassistant.connectedSurfaceTitle(ConnectedSurface.Tab(AppTab.EMERGENCY)),
        )
        assertEquals("Refresh inbox", za.org.congregationassistant.refreshDescription(ConnectedSurface.Inbox))
        assertEquals(
            "Refresh directory",
            za.org.congregationassistant.refreshDescription(ConnectedSurface.Tab(AppTab.DIRECTORY)),
        )
        assertEquals(
            "Refresh assignments",
            za.org.congregationassistant.refreshDescription(ConnectedSurface.Tab(AppTab.ASSIGNMENTS)),
        )
    }
}
