package za.org.congregationassistant.ui

import java.io.IOException
import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftProblem
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.InboxNotification
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.OfflineFollowUpPick
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.ScheduleDraftDetail
import za.org.congregationassistant.notifications.ParticipantNotificationDeepLink
import za.org.congregationassistant.notifications.ParticipantNotificationDestination
import za.org.congregationassistant.notifications.ScheduleItemLink
import za.org.congregationassistant.notifications.inboxItemDeepLink
import za.org.congregationassistant.ui.screens.nextPublicTalk

/** The words and the state of schedules that wait to be published. */
class ScheduleDraftsTest {
    private val originalLocale = Locale.getDefault()

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private val fixture = MeetingsContractHarness("contracts/fixtures/mobile-schedule-drafts-v1.json").fixture
    private val participant = MeetingsContractHarness("contracts/fixtures/mobile-schedule-participant-v1.json").fixture
    private val january = YearMonth.of(2030, 1)
    private val today = LocalDate.of(2030, 1, 9)
    private val detail = JsonCodec.scheduleDraftDetail(fixture.getJSONObject("detail").toString())

    private fun schedule(change: JSONObject.() -> Unit = {}): Schedule =
        JsonCodec.schedule(JSONObject(participant.toString()).apply(change).toString())

    private fun planned(drafts: JSONArray = fixture.getJSONArray("drafts")) = schedule { put("drafts", drafts) }

    private fun draft(published: Boolean, waiting: Int, first: LocalDate? = LocalDate.of(2030, 1, 15), urgent: Boolean = false) = ScheduleDraft(
        kind = DraftKind.MIDWEEK,
        month = january,
        published = published,
        waiting = waiting,
        people = waiting,
        firstDate = first,
        daysLeft = null,
        urgent = urgent,
    )

    private fun bar(draft: ScheduleDraft) = draftBarText(draft, today)

    private fun phoneState(mode: DeviceMode, scopes: List<String>) = AppUiState(
        session = AppSession(deviceId = "device-1", mode = mode, scopes = scopes),
    )

    @Test
    fun `the bar says what waits, and a published month without a draft has none`() {
        assertNull(bar(draft(published = true, waiting = 0)))

        val hidden = requireNotNull(bar(draft(published = false, waiting = 23)))
        assertEquals("January 2030 is not published yet. 23 names are hidden from publishers.", hidden.message)
        assertEquals("Publish January…", hidden.button)
        assertEquals("Publish the midweek schedule for January 2030", hidden.buttonLabel)
        assertFalse(hidden.urgent)
        assertEquals(
            "January 2030 is not published yet. 1 name is hidden from publishers.",
            bar(draft(published = false, waiting = 1))?.message,
        )

        val empty = requireNotNull(bar(draft(published = false, waiting = 0, first = null)))
        assertEquals("January 2030 is not published yet. Names you choose stay hidden until you publish.", empty.message)
        assertNull(empty.button)

        val filled = requireNotNull(bar(draft(published = true, waiting = 4)))
        assertEquals("4 names in January 2030 wait to be published.", filled.message)
        assertEquals("Publish 4 names…", filled.button)
        val one = requireNotNull(bar(draft(published = true, waiting = 1)))
        assertEquals("1 name in January 2030 waits to be published.", one.message)
        assertEquals("Publish 1 name…", one.button)
    }

    @Test
    fun `a month whose first meeting is near says when it is`() {
        fun near(first: LocalDate?) = requireNotNull(bar(draft(published = false, waiting = 2, first = first, urgent = true)))
        assertTrue(near(LocalDate.of(2030, 1, 15)).urgent)
        assertTrue(near(LocalDate.of(2030, 1, 15)).message.endsWith("publishers. The first is on Tuesday 15 January."))
        assertTrue(near(today).message.endsWith("The first is today."))
        assertTrue(near(today.plusDays(1)).message.endsWith("The first is tomorrow."))
        // A copy saved on the phone can be older than that day.
        assertTrue(near(today.minusDays(1)).message.endsWith("publishers."))
        assertFalse(bar(draft(published = true, waiting = 2))?.message.orEmpty().contains("The first"))
    }

    @Test
    fun `draft bar titles and overview draft lines name each schedule and month`() {
        val support = draft(published = false, waiting = 6, first = today.plusDays(1), urgent = true).copy(kind = DraftKind.SUPPORT)
        val talks = draft(published = false, waiting = 2, first = LocalDate.of(2030, 1, 19), urgent = true).copy(kind = DraftKind.PUBLIC_TALKS)
        val service = draft(published = false, waiting = 1, first = null, urgent = false).copy(kind = DraftKind.SERVICE)
        assertEquals("Support roster — January 2030", draftBarTitle(support))
        assertEquals("Public talks — January 2030", draftBarTitle(talks))
        assertEquals("Field service schedule — January 2030", draftBarTitle(service))
        assertEquals("Midweek schedule — January 2030", draftBarTitle(draft(published = false, waiting = 1)))

        assertEquals("Publish the support roster", draftNeedTitle(support))
        assertEquals("January 2030: 6 names, the first is tomorrow", draftNeedLine(support, today))
        assertEquals("January 2030: 2 names, the first is on Saturday 19 January", draftNeedLine(talks, today))
        assertEquals("January 2030: 1 name", draftNeedLine(service, today))
    }

    @Test
    fun `the dialog names every name with who is told and what needs a look`() {
        assertEquals("Publish the support roster for January 2030?", publishDraftTitle(detail.draft.kind, detail.draft.month))
        // One of the two has no app, so only the other gets a notice.
        assertEquals("1 person will get a notice, and everyone will see these names.", publishDraftSummary(detail))
        assertEquals("1 person doesn’t use the app: tell them yourself.", publishDraftWithoutApp(detail))
        assertEquals("12 people don’t use the app: tell them yourself.", publishDraftWithoutApp(detail.copy(withoutApp = 12)))
        assertEquals("Everyone will see these names. Nobody gets a notice.", publishDraftSummary(detail.copy(withoutApp = 2)))
        assertNull(publishDraftWithoutApp(detail.copy(withoutApp = 0)))
        fun told(people: Int, names: Int = 2) = publishDraftSummary(
            detail.copy(draft = detail.draft.copy(people = people), withoutApp = 0, picks = detail.picks.take(names)),
        )
        assertEquals("2 people will get a notice, and everyone will see these names.", told(people = 2))
        assertEquals("1 person will get a notice, and everyone will see this name.", told(people = 1, names = 1))
        assertEquals("Everyone will see these names. Nobody gets a notice.", told(people = 0))

        assertEquals("1 name needs a look.", publishDraftProblems(detail))
        assertEquals("2 names need a look.", publishDraftProblems(detail.copy(picks = detail.picks.map { it.copy(problem = DraftProblem.LEFT) })))
        assertNull(publishDraftProblems(detail.copy(picks = detail.picks.take(1))))
        assertEquals("Away on this date", draftProblemText(DraftProblem.AWAY))
        assertEquals("No longer in the congregation", draftProblemText(DraftProblem.LEFT))

        val (attendant) = detail.picks
        assertEquals("Jordan Example — Welcome attendant", draftPickLine(attendant))
        assertEquals(
            "Nobody chosen yet — Public talk (No. 12 — Example title)",
            draftPickLine(attendant.copy(name = "", label = "Public talk", context = "No. 12 — Example title")),
        )
        assertEquals("Published. 12 people get a notice.", draftPublishedNotice(12))
        assertEquals("Published. 1 person gets a notice.", draftPublishedNotice(1))
        assertEquals("Published.", draftPublishedNotice(0))
    }

    @Test
    fun `Publish waits for the names, and an archived month has none`() {
        val open = ScheduleDraftUiState(DraftKind.SUPPORT, january, loading = false, detail = detail)
        assertTrue(open.canPublish)
        assertFalse(ScheduleDraftUiState(DraftKind.SUPPORT, january).canPublish)
        assertFalse(open.copy(publishing = true).canPublish)
        assertFalse(open.copy(loading = true).canPublish)
        assertFalse(open.copy(detail = detail.copy(archived = true)).canPublish)
        assertFalse(open.copy(detail = detail.copy(picks = emptyList())).canPublish)
        assertFalse(
            open.copy(
                publishedHandoff = PublishedDraftHandoff(
                    told = 1,
                    withoutApp = 1,
                    offlineGroups = listOf(OfflineFollowUpGroup("Robin Example", "Robin Example — Thu 10 Jan (Stage)")),
                    copyText = "Robin Example — Thu 10 Jan (Stage)",
                ),
            ).canPublish,
        )
        // Android's own dialog waits until this one closes.
        assertTrue(AppUiState(scheduleDraft = open).appDialogOpen())
    }

    @Test
    fun `conflicts and offline follow-up are grouped cleanly for review and copying`() {
        val conflicts = publishConflictItems(detail.picks)
        assertEquals(1, conflicts.size)
        assertEquals("Robin Example", conflicts.single().name)
        assertEquals("Away on this date", conflicts.single().reason)
        assertTrue(conflicts.single().summary.contains("Robin Example — Welcome attendant"))

        assertEquals(listOf("Robin Example — Thu 17 Jan (Welcome attendant)"), offlineFollowUpGroups(detail.offlineFollowUp).map { it.line })
        val groupedByPerson = offlineFollowUpGroups(
            listOf(
                OfflineFollowUpPick(LocalDate.of(2030, 1, 10), "14", "Robin Example", "Stage", ""),
                OfflineFollowUpPick(LocalDate.of(2030, 1, 17), "14", "Robin Example", "Roving mic", ""),
            ),
        )
        assertEquals("Robin Example — Thu 10 Jan (Stage), Thu 17 Jan (Roving mic)", groupedByPerson.single().line)

        val groupedFromPublish = offlineFollowUpGroups(
            listOf(
                OfflineFollowUpPick(LocalDate.of(2030, 1, 10), "14", "Robin Example", "Stage", ""),
                OfflineFollowUpPick(LocalDate.of(2030, 1, 14), "22", "Morgan Example", "Public talk", "No. 12"),
            ),
        )
        assertEquals(
            "Robin Example — Thu 10 Jan (Stage)\nMorgan Example — Mon 14 Jan (Public talk (No. 12))",
            formatOfflineFollowUpText(groupedFromPublish),
        )
        assertEquals("Everyone can see these names. Nobody gets a notice.", publishedHandoffSummary(0))
        assertEquals("1 person gets a notice, and everyone can see these names.", publishedHandoffSummary(1))
        assertEquals("5 people get a notice, and everyone can see these names.", publishedHandoffSummary(5))
    }

    @Test
    fun `an answer that did not come is not taken for a refusal`() {
        assertEquals(PublishDraftFailure.UNCERTAIN, publishDraftFailure(IOException("timeout")))
        assertEquals(PublishDraftFailure.UNCERTAIN, publishDraftFailure(ApiException(503, "unavailable", "Busy")))
        assertEquals(PublishDraftFailure.REFUSED, publishDraftFailure(ApiException(403, "clm_forbidden", "No")))
        // Reading the month again says whether it went through.
        fun after(published: Boolean, names: Int): ScheduleDraftDetail =
            detail.copy(draft = detail.draft.copy(published = published), picks = detail.picks.take(names))
        assertTrue(wentThrough(after(published = true, names = 0)))
        assertFalse(wentThrough(after(published = true, names = 1)))
        assertFalse(wentThrough(after(published = false, names = 0)))
    }

    @Test
    fun `a copied text with a waiting name says so once`() {
        assertEquals("Welcome: Jordan", draftMarkedText("Welcome: Jordan", waits = false))
        val marked = draftMarkedText("Welcome: Jordan", waits = true)
        assertEquals("Draft, not published yet\n\nWelcome: Jordan", marked)
        // WordPress may have put the line there itself.
        assertEquals(marked, draftMarkedText(marked, waits = true))
    }

    @Test
    fun `a phone publishes the schedules it may change, and none with an older plugin`() {
        fun phone(schedule: Schedule, vararg scopes: String) =
            phoneState(DeviceMode.ADMIN, listOf("schedule:read") + scopes).copy(schedule = schedule)
        assertEquals(
            setOf(DraftKind.MIDWEEK, DraftKind.PUBLIC_TALKS),
            phone(planned(), "schedule:swap", "public-talks:swap").publishableDrafts(),
        )
        assertEquals(emptySet<DraftKind>(), phone(schedule(), "schedule:swap").publishableDrafts())
        assertEquals(emptySet<DraftKind>(), phone(planned()).publishableDrafts())
    }

    @Test
    fun `an urgent draft is one of the things that need the planner`() {
        fun phone(schedule: Schedule) = phoneState(DeviceMode.ADMIN, listOf("schedule:read", "schedule:swap")).copy(
            schedule = schedule,
            adminDataFresh = true,
        )
        fun count(schedule: Schedule, date: LocalDate = today) = adminNeeds(phone(schedule), date).count(AdminNeedKind.DRAFTS_TO_PUBLISH)
        assertEquals(2, count(planned()))
        assertEquals(listOf(DraftKind.SUPPORT), planned().urgentDrafts(today).map(ScheduleDraft::kind))
        // Not once that day is over, nor while nothing is near, nor for whoever plans nothing.
        assertNull(count(planned(), LocalDate.of(2030, 1, 11)))
        assertNull(count(planned(JSONArray())))
        assertNull(count(schedule()))

        val both = JSONArray(fixture.getJSONArray("drafts").toString()).apply { getJSONObject(0).put("urgent", true) }
        assertEquals(3, count(planned(both)))
        assertEquals(listOf(DraftKind.SUPPORT, DraftKind.MIDWEEK), planned(both).urgentDrafts(today).map(ScheduleDraft::kind))
    }

    @Test
    fun `an account that plans no schedule is not told that a hidden place is open`() {
        val open = schedule {
            val week = getJSONArray("weeks").getJSONObject(0)
            week.getJSONArray("parts").getJSONObject(0).apply {
                put("assignments", JSONArray())
                getJSONArray("assignmentSlots").getJSONObject(0).put("assignment", JSONObject.NULL)
            }
            week.put("supportAssignments", JSONArray())
            getJSONArray("publicTalks").getJSONObject(0).put("chairmanName", JSONObject.NULL).put("chairmanParticipantId", JSONObject.NULL)
        }
        val ids = requireNotNull(meetingCards(open, today)).cards.flatMap { it.openParts }.map(OpenPart::id)
        assertTrue(ids.toString(), listOf("part:part-chairman:main:chairman", "support:hallAttendant", "talk:talk-fixture-1:chairman").all(ids::contains))

        val hidden = open.copy(
            unpublishedMonths = DraftKind.entries.associateWith { setOf(january) },
            publicTalks = open.publicTalks.map { it.copy(notPublished = setOf(DraftTalkRole.CHAIRMAN)) },
        )
        assertEquals(emptyList<OpenPart>(), requireNotNull(meetingCards(hidden, today)).cards.flatMap { it.openParts })
        // Whoever plans one knows better, and still has them to fill.
        assertEquals(ids.toSet(), requireNotNull(meetingCards(hidden.copy(drafts = emptyList(), publicTalks = open.publicTalks), today)).cards.flatMap { it.openParts }.map(OpenPart::id).toSet())

        // The next weekend has no talk: whether there is one is not published.
        val noTalk = open.copy(publicTalks = open.publicTalks.map { it.copy(date = "2030-01-27") })
        fun note(schedule: Schedule) = requireNotNull(meetingCards(schedule, today)).cards.last().note
        assertEquals(MeetingCardNote.NO_TALK, note(noTalk))
        assertEquals(MeetingCardNote.TALK_NOT_PUBLISHED, note(noTalk.copy(unpublishedMonths = mapOf(DraftKind.PUBLIC_TALKS to setOf(january)))))
    }

    @Test
    fun `the next public talk is never a later one`() {
        val published = schedule()
        val talk = published.publicTalks.single()
        val later = talk.copy(id = "talk-later", date = "2030-01-27")
        assertEquals("talk-fixture-1", nextPublicTalk(published, today)?.id)
        assertNull(nextPublicTalk(published, today, notToldOf = true))
        val two = published.copy(publicTalks = listOf(talk, later))
        fun waits(sent: Set<DraftTalkRole>) = two.copy(publicTalks = listOf(talk.copy(draftRoles = sent), later))
        assertNull(nextPublicTalk(waits(setOf(DraftTalkRole.SPEAKER)), today))
        assertEquals("talk-fixture-1", nextPublicTalk(waits(setOf(DraftTalkRole.CHAIRMAN)), today)?.id)
        // The weekend of the 13th has none here, because its month is not published.
        val hidden = published.copy(publicTalks = listOf(later), unpublishedMonths = mapOf(DraftKind.PUBLIC_TALKS to setOf(january)))
        assertNull(nextPublicTalk(hidden, today))
        assertEquals("talk-later", nextPublicTalk(hidden.copy(unpublishedMonths = emptyMap()), today)?.id)
        assertEquals("talk-later", nextPublicTalk(hidden, LocalDate.of(2030, 1, 14))?.id)
    }

    @Test
    fun `the reminder opens the Schedule, in the Inbox and from its notification`() {
        val tabs = listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.SETTINGS)
        assertEquals(AppTab.SCHEDULE, inboxDestinationTab("assignments", tabs, AppTab.SETTINGS, SCHEDULE_DRAFT_INBOX_KIND))
        assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("assignments", tabs - AppTab.SCHEDULE, AppTab.SETTINGS, SCHEDULE_DRAFT_INBOX_KIND))

        val sent = fixture.getJSONObject("inbox")
        val item = InboxNotification(
            id = sent.getString("id"),
            kind = sent.getString("kind"),
            category = sent.getString("category"),
            title = sent.getString("title"),
            body = sent.getString("body"),
            occurrenceDate = sent.getString("occurrenceDate"),
            targetTab = sent.getString("targetTab"),
            createdAt = "2030-01-01 08:00:00",
            readAt = null,
        )
        val link = inboxItemDeepLink(item)
        assertEquals(ParticipantNotificationDestination.SCHEDULE, ParticipantNotificationDeepLink.parse(link))
        assertEquals(ScheduleItemLink("notification-draft", LocalDate.of(2030, 1, 15)), ParticipantNotificationDeepLink.scheduleItem(link))
        // Without a date there is no week to open, and every other item opens the Inbox.
        assertEquals(ParticipantNotificationDeepLink.INBOX_URI, inboxItemDeepLink(item.copy(occurrenceDate = null)))
        assertEquals(ParticipantNotificationDeepLink.INBOX_URI, inboxItemDeepLink(item.copy(kind = "assignment_assigned")))
        listOf(
            "congregation-assistant://my-assignments/schedule",
            "congregation-assistant://my-assignments/schedule/2030-02-30/a",
            "congregation-assistant://my-assignments/schedule/2030-01-15/a/b",
            "congregation-assistant://my-assignments/schedule/2030-01-15/a?b=1",
        ).forEach { other ->
            assertNull(other, ParticipantNotificationDeepLink.parse(other))
            assertNull(other, ParticipantNotificationDeepLink.scheduleItem(other))
        }
    }
}
