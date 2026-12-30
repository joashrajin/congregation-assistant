package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.LocalDate
import za.org.congregationassistant.data.HospitalityGroup
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.PublicTalkCreateRequest
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.data.PublicTalkDetailsRequest
import za.org.congregationassistant.data.PublicTalkPeople
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.VisitingSpeaker
import za.org.congregationassistant.ui.PublicTalkPeopleChoices
import za.org.congregationassistant.ui.withPublicTalk

class PublicTalkEditTest {
    private fun talk(local: Boolean = false) = PublicTalk(
        id = "talk-1",
        date = "2030-01-13",
        talkNumber = null,
        title = "",
        speakerName = if (local) "Sam Local" else "Vic Visitor",
        isLocal = local,
        speakerParticipantId = if (local) "participant-1" else null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 7,
        speakerCongregation = if (local) null else "Hollybank",
        hasMedia = true,
        speakerStays = true,
    )

    private fun host(id: String) = Candidate(id = id, displayName = "Name of $id", workedPreviousWeek = false, groupId = 1)

    private val groupChoices = listOf(HospitalityGroup(1, "Group 1"), HospitalityGroup(2, "Group 2"))

    @Test
    fun `the editor ticks the talk's groups still offered, and sends the groups only when they were changed`() {
        // Group 3 is no longer active: it has no box, and is never sent back.
        val named = talk().copy(hospitalityGroupIds = listOf(3, 1, 2))
        val original = named.detailsDraft(groupChoices)
        assertEquals(listOf(1, 2, 3), original.hospitalityGroupIds)
        assertEquals(listOf(1, 2), offeredHospitalityGroups(original.hospitalityGroupIds, groupChoices))
        // Saved untouched (say, a new song), the groups stay as WordPress has them.
        assertNull(original.copy(songNumber = "12").toRequest(named, original, groupChoices).getOrThrow().hospitalityGroupIds)
        // Changed, the ticked groups still offered are sent.
        assertEquals(listOf(2), original.copy(hospitalityGroupIds = listOf(2, 3)).toRequest(named, original, groupChoices).getOrThrow().hospitalityGroupIds)
        // None ticked lets anyone offer.
        assertEquals(emptyList<Int>(), original.copy(hospitalityGroupIds = listOf(3)).toRequest(named, original, groupChoices).getOrThrow().hospitalityGroupIds)
        assertEquals(emptyList<Int>(), original.copy(hospitalityGroupIds = emptyList()).toRequest(named, original, groupChoices).getOrThrow().hospitalityGroupIds)

        // A ticked group retired while the editor is open is not sent.
        val ticked = original.copy(hospitalityGroupIds = listOf(1, 2))
        assertEquals(listOf(2), ticked.toRequest(named, original, listOf(HospitalityGroup(2, "Group 2"))).getOrThrow().hospitalityGroupIds)

        // A local talk names none: an edit leaves that alone, and ticks made for a visiting
        // speaker are cleared if the talk stays local after all.
        val local = talk(local = true).copy(hospitalityGroupIds = emptyList())
        val localDraft = local.detailsDraft(groupChoices)
        assertNull(localDraft.toRequest(local, localDraft, groupChoices).getOrThrow().hospitalityGroupIds)
        assertEquals(
            emptyList<Int>(),
            localDraft.copy(hospitalityGroupIds = listOf(1)).toRequest(local, localDraft, groupChoices).getOrThrow().hospitalityGroupIds,
        )
        assertEquals(
            listOf(1),
            localDraft.copy(visiting = true, speakerName = "Vic Visitor", hospitalityGroupIds = listOf(1))
                .toRequest(local, localDraft, groupChoices).getOrThrow().hospitalityGroupIds,
        )

        // Without choices (an older plugin, or no active group) nothing is shown or sent.
        assertNull(named.detailsDraft().hospitalityGroupIds)
        assertNull(named.detailsDraft(emptyList()).hospitalityGroupIds)
        assertNull(named.detailsDraft().toRequest(named, named.detailsDraft()).getOrThrow().hospitalityGroupIds)
        // Nor when the talk's stored list couldn't be read: its groups are left alone.
        val unreadable = talk().copy(hospitalityGroupIds = null)
        assertNull(unreadable.detailsDraft(groupChoices).hospitalityGroupIds)
        assertNull(unreadable.detailsDraft(groupChoices).toRequest(unreadable).getOrThrow().hospitalityGroupIds)
        assertNull(offeredHospitalityGroups(null, null))
        assertEquals(emptyList<Int>(), offeredHospitalityGroups(null, groupChoices))
        assertEquals(listOf(2), offeredHospitalityGroups(listOf(2, 2, 9), groupChoices))
    }

    /**
     * The boxes an editor starts with ticked, in the shared contract fixture
     * contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json; WordPress's talk
     * dialog and the iPad's editor are checked against the same expectations.
     */
    @Test
    fun `the editor starts with the fixture's groups ticked`() {
        val editor = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json")))
            .getJSONObject("editor")
        val choices = editor.getJSONArray("hospitalityGroupChoices").let { list ->
            List(list.length()) { index -> list.getJSONObject(index).let { HospitalityGroup(it.getInt("id"), it.getString("label")) } }
        }
        val talks = editor.getJSONObject("talks")
        for (id in talks.keys()) {
            val expected = talks.getJSONObject(id)
            val stored = expected.getJSONArray("hospitalityGroupIds").let { list -> List(list.length()) { list.getInt(it) } }
            val preselected = expected.getJSONArray("preselected").let { list -> List(list.length()) { list.getInt(it) } }
            val draft = talk().copy(id = id, hospitalityGroupIds = stored).detailsDraft(choices)
            assertEquals(id, preselected, choices.map(HospitalityGroup::id).filter { it in draft.hospitalityGroupIds.orEmpty() })
            assertEquals(id, preselected, offeredHospitalityGroups(draft.hospitalityGroupIds, choices))
        }
    }

    @Test
    fun `a new talk names groups only for a visiting speaker, and only those offered`() {
        val visiting = NEW_PUBLIC_TALK_DRAFT.copy(visiting = true, speakerName = "Vic Visitor", hospitalityGroupIds = listOf(2))
        val date = LocalDate.of(2030, 1, 13)
        assertEquals(listOf(2), visiting.toCreateRequest(date, null, choices = groupChoices).getOrThrow().hospitalityGroupIds)
        // A ticked group retired while Add talk is open is not sent.
        assertEquals(emptyList<Int>(), visiting.toCreateRequest(date, null, choices = listOf(HospitalityGroup(1, "Group 1"))).getOrThrow().hospitalityGroupIds)
        // With no choices now, nothing is sent.
        assertNull(visiting.toCreateRequest(date, null).getOrThrow().hospitalityGroupIds)
        assertNull(visiting.copy(visiting = false).toCreateRequest(date, "participant-1", choices = groupChoices).getOrThrow().hospitalityGroupIds)
        assertNull(
            NEW_PUBLIC_TALK_DRAFT.copy(visiting = true, speakerName = "Vic Visitor").toCreateRequest(date, null, choices = groupChoices)
                .getOrThrow().hospitalityGroupIds,
        )
    }

    @Test
    fun `the new talk's ticked groups survive Android recreating the screen`() {
        val scope = object : androidx.compose.runtime.saveable.SaverScope {
            override fun canBeSaved(value: Any): Boolean = true
        }
        for (draft in listOf(
            NEW_PUBLIC_TALK_DRAFT.copy(hospitalityGroupIds = listOf(1, 2)),
            NEW_PUBLIC_TALK_DRAFT.copy(hospitalityGroupIds = emptyList()),
            NEW_PUBLIC_TALK_DRAFT,
        )) {
            val saved = with(PublicTalkDetailsDraftSaver) { scope.save(draft) }!!
            assertEquals(draft, PublicTalkDetailsDraftSaver.restore(saved))
        }
        // A draft saved by an app before 0.37.0 has no ninth item: no groups offered.
        val older = listOf<Any>("", "", "", false, "", "", false, false)
        assertNull(PublicTalkDetailsDraftSaver.restore(older)?.hospitalityGroupIds)
        assertNull(PublicTalkDetailsDraftSaver.restore(older)?.hospitalityHostId)
        // A draft saved before hospitalityHostId existed has 9 items: host stays null.
        val nineItem = listOf<Any>("", "", "", true, "Vic", "Hollybank", false, false, listOf(1))
        assertNull(PublicTalkDetailsDraftSaver.restore(nineItem)?.hospitalityHostId)
        // A draft with a hospitality host survives recreation.
        val withHost = NEW_PUBLIC_TALK_DRAFT.copy(visiting = true, speakerName = "Vic Visitor", hospitalityHostId = "host-1")
        val savedHost = with(PublicTalkDetailsDraftSaver) { scope.save(withHost) }!!
        assertEquals(withHost, PublicTalkDetailsDraftSaver.restore(savedHost))
    }

    @Test
    fun `the editor sends hospitalityHostId only when changed and clears it for a local speaker`() {
        val visiting = talk().copy(hospitalityHostId = "host-1")
        val original = visiting.detailsDraft()
        assertEquals("host-1", original.hospitalityHostId)

        // Untouched save omits hospitalityHostId (updateHospitalityHost is false).
        val untouched = original.copy(songNumber = "12").toRequest(visiting, original).getOrThrow()
        assertFalse(untouched.updateHospitalityHost)

        // Reassigned host sends the new id.
        val reassigned = original.copy(hospitalityHostId = "host-2").toRequest(visiting, original).getOrThrow()
        assertTrue(reassigned.updateHospitalityHost)
        assertEquals("host-2", reassigned.hospitalityHostId)

        // Cleared host sends null with updateHospitalityHost = true.
        val cleared = original.copy(hospitalityHostId = null).toRequest(visiting, original).getOrThrow()
        assertTrue(cleared.updateHospitalityHost)
        assertNull(cleared.hospitalityHostId)

        // New visiting talk sends chosen host; local talk omits it.
        val date = LocalDate.of(2030, 1, 13)
        val hosts = listOf(host("host-1"))
        val createVisiting = NEW_PUBLIC_TALK_DRAFT.copy(visiting = true, speakerName = "Vic Visitor", hospitalityHostId = "host-1")
            .toCreateRequest(date, null, hosts = hosts).getOrThrow()
        assertEquals("host-1", createVisiting.hospitalityHostId)
        val createLocal = NEW_PUBLIC_TALK_DRAFT.copy(visiting = false, hospitalityHostId = "host-1")
            .toCreateRequest(date, "participant-1", hosts = hosts).getOrThrow()
        assertNull(createLocal.hospitalityHostId)
    }

    @Test
    fun `the same host chosen again for a new speaker is sent, because WordPress releases the host with the speaker`() {
        val visiting = talk().copy(hospitalityHostId = "host-1")
        val original = visiting.detailsDraft()
        for (newSpeaker in listOf(original.copy(speakerName = "Another Visitor"), original.copy(speakerCongregation = "Riverside"))) {
            val sameHost = newSpeaker.toRequest(visiting, original).getOrThrow()
            assertTrue(sameHost.updateHospitalityHost)
            assertEquals("host-1", sameHost.hospitalityHostId)
        }
        // A visiting speaker in place of a local one.
        val local = talk(local = true)
        val instead = local.detailsDraft().copy(visiting = true, speakerName = "Vic Visitor", hospitalityHostId = "host-1")
            .toRequest(local, local.detailsDraft()).getOrThrow()
        assertTrue(instead.updateHospitalityHost)
        // Nobody was hosting and nobody is chosen: nothing to send, so a plugin without hosts takes the save too.
        val noHost = talk().detailsDraft()
        assertFalse(noHost.copy(speakerName = "Another Visitor").toRequest(talk(), noHost).getOrThrow().updateHospitalityHost)
    }

    @Test
    fun `a host chosen for another date is left out of a new talk when not offered on its date`() {
        val date = LocalDate.of(2030, 1, 20)
        val draft = NEW_PUBLIC_TALK_DRAFT.copy(visiting = true, speakerName = "Vic Visitor", hospitalityHostId = "host-1")
        assertEquals("host-1", draft.hostOffered(listOf(host("host-2"), host("host-1"))))
        assertNull(draft.hostOffered(listOf(host("host-2"))))
        // Who is free is still loading, or could not be loaded.
        assertNull(draft.hostOffered(null))
        assertNull(draft.copy(hospitalityHostId = null).hostOffered(listOf(host("host-1"))))

        assertNull(draft.toCreateRequest(date, null, hosts = listOf(host("host-2"))).getOrThrow().hospitalityHostId)
        assertNull(draft.toCreateRequest(date, null, hosts = null).getOrThrow().hospitalityHostId)
    }

    @Test
    fun `the editor offers the people who can host once they are loaded for the talk's date`() {
        val hosts = listOf(host("host-1"))
        val people = PublicTalkPeople(emptyList(), emptyList(), emptyList(), hosts)
        assertEquals(hosts, PublicTalkPeopleChoices("2030-01-13", people, loading = false).hostsOffered())
        assertNull(PublicTalkPeopleChoices("2030-01-13").hostsOffered())
        assertNull(PublicTalkPeopleChoices("2030-01-13", loading = false, error = "The connection timed out.").hostsOffered())
        assertNull((null as PublicTalkPeopleChoices?).hostsOffered())
    }

    @Test
    fun `blank number and song stay unknown and the visiting speaker is entered by hand`() {
        val request = talk().detailsDraft().copy(title = "  Why Pray?  ").toRequest(talk()).getOrThrow()
        assertEquals(
            PublicTalkDetailsRequest(
                talkId = "talk-1",
                talkNumber = null,
                title = "Why Pray?",
                songNumber = null,
                visitingSpeaker = VisitingSpeaker("Vic Visitor", "Hollybank"),
                hasMedia = true,
                speakerStays = true,
                expectedVersion = 7,
            ),
            request,
        )
    }

    @Test
    fun `numbers must be from 1 to 999 or blank`() {
        val draft = talk().detailsDraft()
        assertEquals(23, draft.copy(talkNumber = " 23 ").toRequest(talk()).getOrThrow().talkNumber)
        assertEquals(999, draft.copy(songNumber = "999").toRequest(talk()).getOrThrow().songNumber)
        for (bad in listOf("0", "1000", "-5", "12a")) {
            assertTrue(bad, draft.copy(talkNumber = bad).toRequest(talk()).isFailure)
            assertTrue(bad, draft.copy(songNumber = bad).toRequest(talk()).isFailure)
        }
    }

    @Test
    fun `text limits match the server and count characters`() {
        val draft = talk().detailsDraft()
        assertTrue(draft.copy(title = "😀".repeat(200)).toRequest(talk()).isSuccess)
        assertTrue(draft.copy(title = "😀".repeat(201)).toRequest(talk()).isFailure)
        assertTrue(draft.copy(speakerName = "a".repeat(120)).toRequest(talk()).isSuccess)
        assertTrue(draft.copy(speakerName = "a".repeat(121)).toRequest(talk()).isFailure)
        assertTrue(draft.copy(speakerCongregation = "a".repeat(121)).toRequest(talk()).isFailure)
        assertEquals(
            "Enter the visiting speaker's name.",
            draft.copy(speakerName = "  ").toRequest(talk()).exceptionOrNull()?.message,
        )
    }

    @Test
    fun `a local talk keeps its speaker unless a visiting one is entered`() {
        val local = talk(local = true)
        val draft = local.detailsDraft()
        assertFalse(draft.visiting)
        assertNull(draft.toRequest(local).getOrThrow().visitingSpeaker)
        assertEquals(
            VisitingSpeaker("Vic Visitor", ""),
            draft.copy(visiting = true, speakerName = "Vic Visitor").toRequest(local).getOrThrow().visitingSpeaker,
        )
    }

    @Test
    fun `a different speaker is a new speaker, however it is spaced`() {
        val original = talk().detailsDraft()
        assertFalse(original.copy(speakerName = " Vic   Visitor ").speakerChangedFrom(original))
        assertTrue(original.copy(speakerName = "Another Visitor").speakerChangedFrom(original))
        assertTrue(original.copy(speakerCongregation = "Elsewhere").speakerChangedFrom(original))
        val local = talk(local = true).detailsDraft()
        assertTrue(local.copy(visiting = true, speakerName = "Vic").speakerChangedFrom(local))
        assertFalse(local.copy(title = "New title").speakerChangedFrom(local))
    }

    @Test
    fun `only the changed talk is replaced in the schedule`() {
        val schedule = Schedule(
            from = "2030-01-01",
            to = "2030-01-31",
            weeks = emptyList(),
            serviceAssignments = emptyList(),
            publicTalks = listOf(talk(), talk().copy(id = "talk-2")),
        )
        val changed = schedule.withPublicTalk("talk-2") { it.copy(title = "Changed") }
        assertEquals(listOf("", "Changed"), changed.publicTalks.map { it.title })
    }

    @Test
    fun aNewTalkCanGoOnTheNextFreeWeekendDates() {
        val today = LocalDate.parse("2026-10-14") // a Wednesday
        val schedule = Schedule(
            from = "2026-10-01",
            to = "2027-01-01",
            weeks = emptyList(),
            serviceAssignments = emptyList(),
            publicTalks = listOf(
                talk().copy(id = "a", date = "2026-10-18"),
                talk().copy(id = "b", date = "2026-10-25", status = "cancelled"),
            ),
            terminology = ScheduleTerminology(weekendMeetingDay = "sunday"),
        )
        // The 18th has a talk; a cancelled talk leaves the 25th free.
        assertEquals(
            listOf("2026-10-25", "2026-11-01", "2026-11-08"),
            freePublicTalkDates(schedule, today, count = 3).map(LocalDate::toString),
        )
        // An event that cancels the weekend meeting takes the whole week; one that cancels the other meeting none.
        val event = PublicSpecialEvent("event-1", SpecialEventType.ASSEMBLY, "Assembly", "2026-10-31", "2026-10-31", cancelsMidweek = false, cancelsWeekend = true)
        assertEquals(
            listOf("2026-10-25", "2026-11-08"),
            freePublicTalkDates(schedule.copy(specialEvents = listOf(event)), today, count = 2).map(LocalDate::toString),
        )
        assertEquals(
            listOf("2026-10-25", "2026-11-01"),
            freePublicTalkDates(schedule.copy(specialEvents = listOf(event.copy(cancelsMidweek = true, cancelsWeekend = false))), today, count = 2)
                .map(LocalDate::toString),
        )
        // A Saturday meeting, and today counts when it is the meeting day.
        val saturday = schedule.copy(publicTalks = emptyList(), terminology = ScheduleTerminology(weekendMeetingDay = "saturday"))
        assertEquals(listOf("2026-10-17"), freePublicTalkDates(saturday, today, count = 1).map(LocalDate::toString))
        assertEquals(listOf("2026-10-17"), freePublicTalkDates(saturday, LocalDate.parse("2026-10-17"), count = 1).map(LocalDate::toString))
        // Only dates in the loaded schedule are offered: a later one may already have a talk.
        val offered = freePublicTalkDates(saturday, today, count = 100)
        assertEquals("2026-12-26", offered.last().toString())
        assertEquals(11, offered.size)
        assertEquals(listOf("2027-01-01"), freePublicTalkDates(schedule.copy(publicTalks = emptyList(), terminology = ScheduleTerminology(weekendMeetingDay = "friday")), LocalDate.parse("2026-12-30")).map(LocalDate::toString))
        // Without a loaded schedule nothing is offered.
        assertEquals(emptyList<LocalDate>(), freePublicTalkDates(null, today))
        assertEquals(emptyList<LocalDate>(), freePublicTalkDates(schedule.copy(to = ""), today))
    }

    @Test
    fun aNewTalkNamesItsLocalSpeakerOrAVisitingOne() {
        val date = LocalDate.parse("2026-10-25")
        val blank = PublicTalkDetailsDraft("", "", "", false, "", "", false, false)
        assertEquals(
            PublicTalkCreateRequest("2026-10-25", null, "", null, "p-elder", null, false, false),
            blank.toCreateRequest(date, "p-elder").getOrThrow(),
        )
        // WordPress keeps no local talk without its speaker.
        assertEquals(CHOOSE_LOCAL_SPEAKER_MESSAGE, blank.toCreateRequest(date, null).exceptionOrNull()?.message)
        assertEquals(CHOOSE_LOCAL_SPEAKER_MESSAGE, blank.toCreateRequest(date, " ").exceptionOrNull()?.message)
        // A visiting speaker sends no local one, even if a brother was picked first.
        assertEquals(
            PublicTalkCreateRequest("2026-10-25", 23, "Why Pray?", 54, null, VisitingSpeaker("Vic Visitor", "Hollybank"), true, true),
            blank.copy(talkNumber = " 23 ", title = " Why Pray? ", songNumber = "54", visiting = true, speakerName = "Vic Visitor ", speakerCongregation = "Hollybank", hasMedia = true, speakerStays = true)
                .toCreateRequest(date, "p-elder").getOrThrow(),
        )
        assertEquals(
            "Enter the visiting speaker's name.",
            blank.copy(visiting = true).toCreateRequest(date, null).exceptionOrNull()?.message,
        )
        // The chairman and reader go with the talk when chosen, and must be other brothers.
        assertEquals(
            PublicTalkCreateRequest("2026-10-25", null, "", null, "p-elder", null, false, false, "p-chair", "p-reader"),
            blank.toCreateRequest(date, "p-elder", "p-chair", "p-reader").getOrThrow(),
        )
        assertEquals(
            DIFFERENT_TALK_PEOPLE_MESSAGE,
            blank.toCreateRequest(date, "p-elder", "p-elder", null).exceptionOrNull()?.message,
        )
        assertEquals(
            DIFFERENT_TALK_PEOPLE_MESSAGE,
            blank.toCreateRequest(date, "p-elder", "p-chair", "p-chair").exceptionOrNull()?.message,
        )
        // A brother picked as local speaker before switching to a visiting one is not counted.
        assertEquals(
            "p-elder",
            blank.copy(visiting = true, speakerName = "Vic Visitor").toCreateRequest(date, "p-elder", "p-elder", null)
                .getOrThrow().chairmanParticipantId,
        )
        // A field's own problem is shown before the missing speaker.
        assertEquals(
            "Talk number must be a number from 1 to 999, or left blank.",
            blank.copy(talkNumber = "0").toCreateRequest(date, null).exceptionOrNull()?.message,
        )
    }

    @Test
    fun aBrotherOnTheSupportRosterIsMarkedNotHidden() {
        val seth = Candidate("p-seth", "Seth Holloway", workedPreviousWeek = false, groupId = 1, onSupportRoster = true)
        assertEquals(ON_SUPPORT_ROSTER_NOTE, talkCandidateNote(seth))
        assertEquals("$ON_SUPPORT_ROSTER_NOTE. Had an assignment last week", talkCandidateNote(seth.copy(workedPreviousWeek = true)))
        assertEquals(null, talkCandidateNote(seth.copy(onSupportRoster = false)))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}
