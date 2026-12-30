package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class PublicTalkHospitalityJsonTest {
    private fun schedule(talkExtras: String): Schedule = JsonCodec.schedule(
        """
        {
          "contractVersion": 2,
          "from": "2030-01-01",
          "to": "2030-01-31",
          "weeks": [],
          "serviceAssignments": [],
          "publicTalks": [{
            "id": "talk-1",
            "date": "2030-01-13",
            "talkNumber": null,
            "title": "",
            "speakerName": "Vic Visitor",
            "isLocal": false,
            "speakerParticipantId": null,
            "chairmanParticipantId": null,
            "chairmanName": null,
            "watchtowerReaderParticipantId": null,
            "watchtowerReaderName": null,
            "songNumber": null,
            "status": "planned",
            "rowVersion": 4$talkExtras
          }]
        }
        """.trimIndent(),
    )

    @Test
    fun `a talk carries its hospitality and the manager fields`() {
        val talk = schedule(
            """,
            "hospitality": {"canOffer": true, "arranged": true, "mine": false, "hostName": " Ada Host "},
            "speakerCongregation": "Hollybank",
            "hasMedia": true,
            "speakerStays": false""",
        ).publicTalks.single()

        assertEquals(PublicTalkHospitality(canOffer = true, arranged = true, mine = false, hostName = "Ada Host", hostShown = true), talk.hospitality)
        assertEquals("Hollybank", talk.speakerCongregation)
        assertEquals(true, talk.hasMedia)
        assertEquals(false, talk.speakerStays)
        assertNull(talk.talkNumber)
        assertNull(talk.songNumber)
    }

    @Test
    fun `an older server has no hospitality and no manager fields`() {
        val talk = schedule("").publicTalks.single()
        assertNull(talk.hospitality)
        assertNull(talk.speakerCongregation)
        assertNull(talk.hasMedia)
        assertNull(talk.speakerStays)
    }

    @Test
    fun `a malformed hospitality value hides the offer but keeps the schedule`() {
        val talk = schedule(""", "hospitality": {"canOffer": true, "arranged": false, "mine": true}""").publicTalks.single()
        assertNull(talk.hospitality)
        assertEquals("talk-1", talk.id)
    }

    @Test
    fun `the answer to an offer is read strictly`() {
        assertEquals(
            PublicTalkHospitality(canOffer = true, arranged = true, mine = true),
            JsonCodec.publicTalkHospitalityResponse("""{"hospitality": {"canOffer": true, "arranged": true, "mine": true}}"""),
        )
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.publicTalkHospitalityResponse("""{"hospitality": {"canOffer": true, "arranged": false, "mine": true}}""")
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.publicTalkHospitalityResponse("""{"hospitality": {"canOffer": "yes", "arranged": false, "mine": false}}""")
        }
    }

    /**
     * Each device's view in contracts/fixtures/mobile-public-talk-hospitality-v1.json, the
     * fixture the plugin's Public_Talk_Hospitality::states is tested with: only a phone that
     * manages public talks is told who hosts, and that no one has offered yet.
     */
    @Test
    fun `only a phone that manages talks is shown who hosts or that no one has offered`() {
        val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-public-talk-hospitality-v1.json")))
        val views = fixture.getJSONObject("views")
        for (view in listOf("manager", "publisher", "host")) {
            val expected = views.getJSONObject(view)
            val manager = expected.getBoolean("manager")
            val states = expected.getJSONObject("states")
            for (talkId in states.keys()) {
                val parsed = JsonCodec.publicTalkHospitalityResponse(
                    JSONObject().put("hospitality", states.getJSONObject(talkId)).toString(),
                )
                assertEquals("$view $talkId", manager, parsed.hostShown)
                if (!manager) assertNull("$view $talkId", parsed.hostName)
            }
        }
        val manager = views.getJSONObject("manager").getJSONObject("states")
        assertEquals(
            "Ada Host",
            JsonCodec.publicTalkHospitalityResponse(JSONObject().put("hospitality", manager.getJSONObject("talk-arranged")).toString()).hostName,
        )
        val noOffer = JsonCodec.publicTalkHospitalityResponse(JSONObject().put("hospitality", manager.getJSONObject("talk-no-offer")).toString())
        assertTrue(noOffer.hostShown)
        assertFalse(noOffer.arranged)
        assertNull(noOffer.hostName)
    }

    /**
     * contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json (plugin 0.1.192): which
     * groups may offer, as every device is told, the editor's choices and each talk's stored
     * groups. The plugin's PHP tests check the same states.
     */
    @Test
    fun `each device reads which groups may offer, and an editor its choices and the stored groups`() {
        val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json")))
        val views = fixture.getJSONObject("views")
        for (view in views.keys()) {
            val states = views.getJSONObject(view).getJSONObject("states")
            for (talkId in states.keys()) {
                val state = states.getJSONObject(talkId)
                val parsed = JsonCodec.publicTalkHospitalityResponse(JSONObject().put("hospitality", state).toString())
                val expected = state.optJSONArray("groups")?.let { groups ->
                    List(groups.length()) { index ->
                        groups.getJSONObject(index).let { HospitalityGroup(it.getInt("id"), it.getString("label")) }
                    }
                }.orEmpty()
                assertEquals("$view $talkId", expected, parsed.groups)
                assertEquals("$view $talkId", state.getBoolean("canOffer"), parsed.canOffer)
            }
        }

        val editor = fixture.getJSONObject("editor")
        val stored = editor.getJSONObject("talks").getJSONObject("talk-two-groups").getJSONArray("hospitalityGroupIds")
        val managed = JsonCodec.schedule(
            JSONObject(
                """
                {"contractVersion": 2, "from": "2030-04-10", "to": "2030-07-09", "weeks": [], "serviceAssignments": [],
                 "publicTalks": [{"id": "talk-two-groups", "date": "2030-05-05", "talkNumber": null, "title": "",
                   "speakerName": "Vic Visitor", "isLocal": false, "speakerParticipantId": null,
                   "chairmanParticipantId": null, "chairmanName": null, "watchtowerReaderParticipantId": null,
                   "watchtowerReaderName": null, "songNumber": null, "status": "planned", "rowVersion": 2}]}
                """.trimIndent(),
            ).apply {
                put("hospitalityGroupChoices", editor.getJSONArray("hospitalityGroupChoices"))
                getJSONArray("publicTalks").getJSONObject(0).put("hospitalityGroupIds", stored)
            }.toString(),
        )
        assertEquals(listOf(HospitalityGroup(1, "Group 1"), HospitalityGroup(2, "Group 2")), managed.hospitalityGroupChoices)
        assertEquals(listOf(1, 2, 3), managed.publicTalks.single().hospitalityGroupIds)
    }

    @Test
    fun `an older plugin has no groups, and a malformed list never loses the schedule`() {
        val older = schedule(""", "hospitality": {"canOffer": true, "arranged": false, "mine": false}""")
        assertNull(older.hospitalityGroupChoices)
        assertNull(older.publicTalks.single().hospitalityGroupIds)
        assertEquals(emptyList<HospitalityGroup>(), older.publicTalks.single().hospitality?.groups)

        // A malformed state hides that talk's offer, as any malformed hospitality does.
        for (groups in listOf(""""Group 2"""", """[{"id": 0, "label": "Group 0"}]""", """[{"id": 2}]""", """[{"id": 2, "label": " "}]""")) {
            val talk = schedule(""", "hospitality": {"canOffer": false, "arranged": false, "mine": false, "groups": $groups}""").publicTalks.single()
            assertNull(groups, talk.hospitality)
            assertEquals("talk-1", talk.id)
        }
        // A malformed stored list offers no choice for that talk.
        assertNull(schedule(""", "hospitalityGroupIds": [2, "3"]""").publicTalks.single().hospitalityGroupIds)
        assertNull(schedule(""", "hospitalityGroupIds": [0]""").publicTalks.single().hospitalityGroupIds)
        val many = (1..41).joinToString(",")
        assertNull(schedule(""", "hospitalityGroupIds": [$many]""").publicTalks.single().hospitalityGroupIds)
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.publicTalkHospitalityResponse(
                """{"hospitality": {"canOffer": false, "arranged": false, "mine": false, "groups": [{"id": 2, "label": "Bad\u0007"}]}}""",
            )
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }

    @Test
    fun `a saved talk reads like a schedule talk`() {
        val talk = JsonCodec.publicTalkDetails(
            """
            {"talk": {
              "id": "talk-1", "date": "2030-01-13", "talkNumber": 23, "title": "Why Pray?",
              "speakerName": "Vic Visitor", "isLocal": false, "speakerParticipantId": null,
              "chairmanParticipantId": null, "chairmanName": null,
              "watchtowerReaderParticipantId": null, "watchtowerReaderName": null,
              "songNumber": 54, "status": "planned", "rowVersion": 5,
              "speakerCongregation": "Hollybank", "hasMedia": false, "speakerStays": true
            }}
            """.trimIndent(),
        )
        assertEquals(23, talk.talkNumber)
        assertEquals(54, talk.songNumber)
        assertEquals(5, talk.rowVersion)
        assertTrue(talk.actionStateValid)
        assertFalse(talk.isLocal)
        assertEquals(true, talk.speakerStays)
        assertNull(talk.hospitalityHostId)
    }

    @Test
    fun `hospitalityHostId on talk and hospitalityHosts on people decode cleanly and remain optional`() {
        val talk = schedule(""", "hospitalityHostId": "host-42" """).publicTalks.single()
        assertEquals("host-42", talk.hospitalityHostId)

        val peopleWithHosts = JsonCodec.publicTalkPeople(
            """
            {
              "candidates": [],
              "chairmen": [],
              "readers": [],
              "hospitalityHosts": [{"id": "host-42", "displayName": "Ada Host"}]
            }
            """.trimIndent(),
        )
        assertEquals(
            listOf(Candidate(id = "host-42", displayName = "Ada Host", workedPreviousWeek = false, groupId = null)),
            peopleWithHosts.hospitalityHosts,
        )

        val olderPeople = JsonCodec.publicTalkPeople(
            """{"candidates": [], "chairmen": [], "readers": []}""",
        )
        assertEquals(emptyList<Candidate>(), olderPeople.hospitalityHosts)
    }
}
