package za.org.congregationassistant

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.EmergencyAddress
import za.org.congregationassistant.data.EmergencyFamilyWriteRequest
import za.org.congregationassistant.data.EmergencyMemberInput
import za.org.congregationassistant.data.EmergencyRecordVersion
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MAX_EMERGENCY_FAMILY_NAME_CHARS
import za.org.congregationassistant.data.MAX_EMERGENCY_FAMILY_NOTES_CHARS
import za.org.congregationassistant.data.MAX_EMERGENCY_INVITE_LABEL_CHARS
import za.org.congregationassistant.data.MAX_EMERGENCY_INVITE_USES
import za.org.congregationassistant.data.MAX_EMERGENCY_RELATIONSHIP_CHARS
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.ui.EmergencyManageUiState
import za.org.congregationassistant.ui.screens.EMERGENCY_INVITE_EXPIRY_ERROR
import za.org.congregationassistant.ui.screens.emergencyInviteMaxUses
import za.org.congregationassistant.ui.screens.fieldServiceSummary
import za.org.congregationassistant.ui.screens.formatFieldServiceTotalHours
import za.org.congregationassistant.ui.screens.parseEmergencyInviteExpiry
import java.math.BigDecimal
import java.nio.file.Files
import java.nio.file.Path

class EmergencyAndFieldServiceParityTest {
    /** contracts/fixtures/mobile-emergency-management-v1.json, shared with the plugin and the web app. */
    private val fixture = JSONObject(
        Files.readString(findRepositoryFile("contracts/fixtures/mobile-emergency-management-v1.json")),
    )

    private fun fixtureText(key: String): String = fixture.getJSONObject(key).toString()

    private fun JSONObject.keyNames(): Set<String> = keys().asSequence().toSet()

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }

    private fun report(
        id: String?,
        participantId: String,
        ministry: Boolean,
        bibleStudies: Int = 0,
        hours: String? = null,
        pioneerAux: Boolean = false,
        pioneerStatus: String = "none",
        participantActive: Boolean = true,
    ) = FieldServiceReport(
        id = id,
        participantId = participantId,
        groupId = 1,
        displayName = "Publisher $participantId",
        month = 11,
        year = 2026,
        ministry = ministry,
        bibleStudies = bibleStudies,
        hours = hours,
        pioneerAux = pioneerAux,
        remarks = null,
        pioneerStatus = pioneerStatus,
        participantActive = participantActive,
    )

    @Test
    fun fieldServiceSummary_savedReportThatDidNotShareIsInNoCategory() {
        val summary = fieldServiceSummary(
            listOf(
                report(id = "r1", participantId = "p1", ministry = true, bibleStudies = 1),
                // Saved, but the publisher did not share: stray hours and studies must not count.
                report(id = "r2", participantId = "p2", ministry = false, bibleStudies = 3, hours = "12"),
                report(
                    id = "r3",
                    participantId = "p3",
                    ministry = false,
                    bibleStudies = 2,
                    hours = "40",
                    pioneerStatus = "regular",
                ),
                report(id = "r4", participantId = "p4", ministry = false, hours = "9", pioneerAux = true),
                report(id = null, participantId = "p5", ministry = false),
            ),
        )
        assertEquals(5, summary.activeTotal)
        assertEquals(4, summary.reportedCount)
        assertEquals(1, summary.missingCount)
        assertEquals(3, summary.notSharedCount)
        assertEquals(0, summary.regularPioneerCount)
        assertEquals(0, summary.regularPioneerStudies)
        assertEquals("0", formatFieldServiceTotalHours(summary.regularPioneerHours))
        assertEquals(0, summary.auxPioneerCount)
        assertEquals("0", formatFieldServiceTotalHours(summary.auxPioneerHours))
        assertEquals(1, summary.publisherCount)
        assertEquals(1, summary.publisherStudies)
        assertEquals("0", formatFieldServiceTotalHours(summary.totalHours))
        assertEquals(1, summary.totalStudies)
    }

    @Test
    fun fieldServiceSummary_inactiveSavedReportThatDidNotShareIsCountedOnce() {
        val summary = fieldServiceSummary(
            listOf(
                report(id = "r1", participantId = "p1", ministry = false, hours = "3", participantActive = false),
            ),
        )
        assertEquals(0, summary.activeTotal)
        assertEquals(0, summary.reportedCount)
        assertEquals(1, summary.inactiveReportedCount)
        assertEquals(1, summary.notSharedCount)
        assertEquals(0, summary.publisherCount)
        assertEquals("0", formatFieldServiceTotalHours(summary.totalHours))
    }

    @Test
    fun fixture_familiesAndParticipantsParse() {
        val overview = JsonCodec.emergencyOverview(fixtureText("families"))
        assertTrue(overview.canManageEmergency)
        assertEquals(listOf(1, 2), overview.groups.map { it.id })
        assertEquals(2, overview.families.size)
        val first = overview.families[0]
        assertEquals("6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001", first.id)
        assertEquals("Example household", first.name)
        assertEquals(2, first.memberCount)
        assertTrue(first.hasRecord)
        assertTrue(first.hasActiveInvite)
        assertFalse(overview.families[1].hasRecord)
        assertFalse(overview.families[1].hasActiveInvite)

        val participants = JsonCodec.emergencyParticipants(fixtureText("participants"))
        assertEquals(3, participants.size)
        assertEquals("a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2001", participants[0].id)
        assertEquals("Alex", participants[0].firstName)
        assertEquals("Example", participants[0].lastName)
        assertEquals(1, participants[0].groupId)
        assertTrue(participants[0].active)
        assertEquals(2, participants[2].groupId)
        assertFalse(participants[2].active)
    }

    @Test
    fun fixture_familyDetailParsesAndEncodesAsTheWriteRequest() {
        val detail = JsonCodec.emergencyFamilyDetail(fixtureText("familyDetail"))
        assertEquals("6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001", detail.id)
        assertEquals(1, detail.groupId)
        assertEquals("Example household", detail.name)
        assertEquals("Blue gate, second house from the corner.", detail.notes)
        assertEquals(2, detail.members.size)
        assertEquals("a3d9e7c0-51f2-4b7e-8c11-5e0b9d4c2001", detail.members[0].participantId)
        assertEquals("Father", detail.members[0].relationship)
        assertTrue(detail.members[0].isPrimaryContact)
        assertTrue(detail.members[0].canReportForFamily)
        assertFalse(detail.members[1].isPrimaryContact)
        assertFalse(detail.members[1].canReportForFamily)
        assertEquals("e2a4c6f8-1b3d-4e5f-9a7c-2d4f6b8a4001", detail.record?.id)
        assertEquals("overseer_entry", detail.record?.source)
        assertNull(detail.record?.consentHash)
        assertEquals("2030-01-09 08:15:00", detail.record?.updatedAt)
        assertEquals(2, detail.invites.size)
        assertEquals("Yearly check", detail.invites[0].label)
        assertEquals("2030-01-23 23:59:59", detail.invites[0].expiresAt)
        assertFalse(detail.invites[0].disabled)
        assertEquals(1, detail.invites[0].maxUses)
        assertEquals(0, detail.invites[0].useCount)
        assertTrue(detail.invites[1].disabled)
        assertEquals(3, detail.invites[1].maxUses)
        assertEquals(1, detail.invites[1].useCount)
        assertEquals("2030-01-05 18:40:00", detail.invites[1].lastUsedAt)

        val expected = fixture.getJSONObject("familyWriteRequest")
        val encoded = JSONObject(
            JsonCodec.encodeEmergencyFamilyWrite(
                EmergencyFamilyWriteRequest(
                    groupId = detail.groupId,
                    name = detail.name,
                    notes = detail.notes.orEmpty(),
                    members = detail.members.map {
                        EmergencyMemberInput(
                            participantId = it.participantId,
                            relationship = it.relationship,
                            isPrimaryContact = it.isPrimaryContact,
                            canReportForFamily = it.canReportForFamily,
                        )
                    },
                ),
            ),
        )
        val bodyKeys = fixture.getJSONObject("routes").getJSONObject("familyCreate").getJSONArray("bodyKeys")
        assertEquals((0 until bodyKeys.length()).map(bodyKeys::getString).toSet(), encoded.keyNames())
        assertEquals(expected.keyNames(), encoded.keyNames())
        assertEquals(expected.getInt("groupId"), encoded.getInt("groupId"))
        assertEquals(expected.getString("name"), encoded.getString("name"))
        assertEquals(expected.getString("notes"), encoded.getString("notes"))
        val expectedMembers = expected.getJSONArray("members")
        val encodedMembers = encoded.getJSONArray("members")
        assertEquals(expectedMembers.length(), encodedMembers.length())
        for (i in 0 until expectedMembers.length()) {
            val want = expectedMembers.getJSONObject(i)
            val got = encodedMembers.getJSONObject(i)
            assertEquals(want.keyNames(), got.keyNames())
            assertEquals(want.getString("participantId"), got.getString("participantId"))
            assertEquals(want.getString("relationship"), got.getString("relationship"))
            assertEquals(want.getBoolean("isPrimaryContact"), got.getBoolean("isPrimaryContact"))
            assertEquals(want.getBoolean("canReportForFamily"), got.getBoolean("canReportForFamily"))
        }
    }

    /** A plugin that compares versions says so; an older one refuses the key, so it never gets it. */
    @Test
    fun fixture_aSaveNamesTheVersionItOpened() {
        val detail = JsonCodec.emergencyFamilyDetail(fixtureText("familyDetail"))
        assertTrue(detail.checksVersion)
        val older = JsonCodec.emergencyFamilyDetail(fixture.getJSONObject("familyDetail").let { JSONObject(it.toString()) }.apply { remove("checksVersion") }.toString())
        assertFalse(older.checksVersion)

        val revealed = JsonCodec.emergencyRevealedRecord(fixtureText("revealedRecord"))
        val expected = fixture.getJSONObject("recordWriteRequest").getString("expectedUpdatedAt")
        val opened = EmergencyManageUiState(activeFamily = detail, revealedRecord = revealed)
        val sent = JSONObject(JsonCodec.encodeEmergencyRecordWrite(revealed.payload, opened.openedRecordVersion()))
        assertEquals(expected, sent.getString("expectedUpdatedAt"))
        // Without a record when the editor opened: null, so that one saved since is not replaced either.
        val added = JSONObject(JsonCodec.encodeEmergencyRecordWrite(revealed.payload, opened.copy(revealedRecord = null).openedRecordVersion()))
        assertTrue(added.has("expectedUpdatedAt") && added.isNull("expectedUpdatedAt"))
        assertNull(opened.copy(activeFamily = older).openedRecordVersion())

        val write = EmergencyFamilyWriteRequest(groupId = 1, name = detail.name, notes = "", members = emptyList())
        assertFalse(JSONObject(JsonCodec.encodeEmergencyFamilyWrite(write)).has("expectedUpdatedAt"))
        val update = JSONObject(JsonCodec.encodeEmergencyFamilyWrite(write.copy(expectedUpdatedAt = detail.updatedAt)))
        val bodyKeys = fixture.getJSONObject("routes").getJSONObject("familyUpdate").getJSONArray("bodyKeys")
        assertEquals((0 until bodyKeys.length()).map(bodyKeys::getString).toSet(), update.keyNames())
        assertEquals("2030-01-08 19:05:00", update.getString("expectedUpdatedAt"))
    }

    @Test
    fun fixture_revealedRecordParsesAndEncodesAsTheWriteRequest() {
        val revealed = JsonCodec.emergencyRevealedRecord(fixtureText("revealedRecord"))
        assertEquals("e2a4c6f8-1b3d-4e5f-9a7c-2d4f6b8a4001", revealed.id)
        assertEquals("6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001", revealed.familyId)
        assertEquals(1, revealed.groupId)
        assertEquals("overseer_entry", revealed.source)
        assertNull(revealed.consentHash)
        assertEquals("2030-01-09 08:15:00", revealed.updatedAt)
        assertEquals("Alex Example", revealed.payload.contactName)
        assertEquals("+27 82 000 0000", revealed.payload.contactPhone)
        assertEquals("alex@example.test", revealed.payload.contactEmail)
        assertEquals("4B", revealed.payload.currentAddress?.unit)
        assertEquals(-26.2041, revealed.payload.currentAddress?.latitude ?: 0.0, 0.0)
        assertEquals(28.0473, revealed.payload.currentAddress?.longitude ?: 0.0, 0.0)
        assertEquals("Robin Sample", revealed.payload.emergencyContactName)
        assertEquals("Sister", revealed.payload.emergencyContactRelationship)
        // An empty text field is read as "not filled in".
        assertNull(revealed.payload.emergencyContactEmail)
        assertNull(revealed.payload.emergencyAddress?.line2)
        assertNull(revealed.payload.emergencyAddress?.latitude)
        assertNull(revealed.payload.emergencyAddress?.longitude)
        assertEquals("Spare key with the neighbour at number 14.", revealed.payload.additionalNotes)

        val expected = fixture.getJSONObject("recordWriteRequest")
        val encoded = JSONObject(JsonCodec.encodeEmergencyRecordWrite(revealed.payload, EmergencyRecordVersion(revealed.updatedAt)))
        assertEquals(expected.keyNames(), encoded.keyNames())
        val wantPayload = expected.getJSONObject("payload")
        val gotPayload = encoded.getJSONObject("payload")
        // entrySource and receivedAt come from the server and are never sent back.
        assertEquals(wantPayload.keyNames(), gotPayload.keyNames())
        for (key in listOf("contactName", "contactPhone", "contactEmail", "emergencyContactName", "additionalNotes")) {
            assertEquals(key, wantPayload.getString(key), gotPayload.getString(key))
        }
        for (addressKey in listOf("currentAddress", "emergencyAddress")) {
            val want = wantPayload.getJSONObject(addressKey)
            val got = gotPayload.getJSONObject(addressKey)
            assertEquals(addressKey, want.keyNames(), got.keyNames())
            for (key in listOf("line1", "city", "country")) {
                assertEquals("$addressKey.$key", want.getString(key), got.getString(key))
            }
        }
        val current = gotPayload.getJSONObject("currentAddress")
        assertEquals(-26.2041, current.getDouble("latitude"), 0.0)
        assertEquals(28.0473, current.getDouble("longitude"), 0.0)
        val emergency = gotPayload.getJSONObject("emergencyAddress")
        assertTrue(emergency.isNull("latitude"))
        assertTrue(emergency.isNull("longitude"))
    }

    @Test
    fun fixture_inviteParsesAndEncodesAsTheCreateRequest() {
        val created = JsonCodec.emergencyInviteCreated(fixtureText("inviteCreated"))
        assertEquals("b5d7f9a1-2c4e-4f60-8b9d-3e5a7c9b5001", created.id)
        assertEquals(fixture.getJSONObject("inviteCreated").getString("token"), created.token)
        assertEquals(fixture.getJSONObject("inviteCreated").getString("link"), created.link)
        assertEquals("2030-01-23", created.expiresAt)
        assertEquals(1, created.maxUses)

        val expected = fixture.getJSONObject("inviteCreateRequest")
        val encoded = JSONObject(
            JsonCodec.encodeEmergencyInviteCreate(
                label = expected.getString("label"),
                expiresAt = parseEmergencyInviteExpiry(" ${expected.getString("expiresAt")} ").date,
                maxUses = expected.getInt("maxUses"),
            ),
        )
        assertEquals(expected.keyNames(), encoded.keyNames())
        assertEquals(expected.getString("label"), encoded.getString("label"))
        assertEquals(expected.getString("expiresAt"), encoded.getString("expiresAt"))
        assertEquals(expected.getInt("maxUses"), encoded.getInt("maxUses"))

        // No date: the key is left out and the server chooses. Uses stay within the server's range.
        val noDate = JSONObject(JsonCodec.encodeEmergencyInviteCreate("", null, 99))
        assertFalse(noDate.has("expiresAt"))
        assertEquals(MAX_EMERGENCY_INVITE_USES, noDate.getInt("maxUses"))
        assertEquals(1, JSONObject(JsonCodec.encodeEmergencyInviteCreate("", null, 0)).getInt("maxUses"))
    }

    @Test
    fun inviteExpiryAndMaxUses_followTheServerRules() {
        assertNull(parseEmergencyInviteExpiry("   ").date)
        assertNull(parseEmergencyInviteExpiry("   ").error)
        assertEquals("2030-01-23", parseEmergencyInviteExpiry("2030-01-23").date)
        assertNull(parseEmergencyInviteExpiry("2030-01-23").error)
        for (wrong in listOf("2030-01-23 23:59:59", "23/01/2030", "2030-02-30", "tomorrow")) {
            val parsed = parseEmergencyInviteExpiry(wrong)
            assertNull(wrong, parsed.date)
            assertEquals(wrong, EMERGENCY_INVITE_EXPIRY_ERROR, parsed.error)
        }
        assertEquals(1, emergencyInviteMaxUses(""))
        assertEquals(1, emergencyInviteMaxUses("0"))
        assertEquals(3, emergencyInviteMaxUses(" 3 "))
        assertEquals(MAX_EMERGENCY_INVITE_USES, emergencyInviteMaxUses("99"))
    }

    @Test
    fun fixture_deletionRequestsParse_withAndWithoutAFamily() {
        val requests = JsonCodec.emergencyDeletionRequests(fixtureText("deletionRequests"))
        assertEquals(2, requests.size)
        assertEquals("d9f1b3a5-4c6e-4a82-9d0f-5b7c9e1d6001", requests[0].id)
        assertEquals("6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001", requests[0].familyId)
        assertEquals(1, requests[0].groupId)
        assertEquals("open", requests[0].status)
        assertEquals("2030-01-09 07:45:00", requests[0].requestedAt)
        assertNull(requests[0].resolvedAt)
        assertNull(requests[1].familyId)
        assertEquals(2, requests[1].groupId)
        assertEquals("resolved", requests[1].status)
        assertEquals("2029-12-21 09:30:00", requests[1].resolvedAt)

        val detail = JsonCodec.emergencyDeletionRequestDetail(fixtureText("deletionRequestDetail"))
        assertEquals("d9f1b3a5-4c6e-4a82-9d0f-5b7c9e1d6001", detail.id)
        assertEquals("6f1c2a6e-3b0d-4c55-9a51-0d2f6f7a1001", detail.familyId)
        assertEquals(1, detail.groupId)
        assertEquals("open", detail.status)
        assertEquals("Alex Example", detail.payload["requesterName"])
        assertEquals("We are moving to another congregation.", detail.payload["reason"])
        assertEquals("2030-01-09 07:45:00", detail.requestedAt)

        // The server sends JSON null, or leaves the key out, when the request has no household.
        val withoutFamily = fixture.getJSONObject("deletionRequestDetail")
        withoutFamily.put("familyId", JSONObject.NULL)
        assertNull(JsonCodec.emergencyDeletionRequestDetail(withoutFamily.toString()).familyId)
        withoutFamily.remove("familyId")
        assertNull(JsonCodec.emergencyDeletionRequestDetail(withoutFamily.toString()).familyId)
        // An ID that is present must still be a valid one.
        withoutFamily.put("familyId", "not a valid id")
        val refused = runCatching { JsonCodec.emergencyDeletionRequestDetail(withoutFamily.toString()) }
        assertTrue(refused.exceptionOrNull() is IllegalArgumentException)

        val resolve = JSONObject(JsonCodec.encodeEmergencyDeletionResolve(true))
        assertEquals(fixture.getJSONObject("deletionRequestResolveRequest").keyNames(), resolve.keyNames())
    }

    @Test
    fun fixture_limitsMatchTheApp() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(limits.getInt("familyNameMax"), MAX_EMERGENCY_FAMILY_NAME_CHARS)
        assertEquals(limits.getInt("familyNotesMax"), MAX_EMERGENCY_FAMILY_NOTES_CHARS)
        assertEquals(limits.getInt("relationshipMax"), MAX_EMERGENCY_RELATIONSHIP_CHARS)
        assertEquals(limits.getInt("inviteLabelMax"), MAX_EMERGENCY_INVITE_LABEL_CHARS)
        assertEquals(limits.getInt("inviteMaxUses"), MAX_EMERGENCY_INVITE_USES)
    }

    @Test
    fun fieldServiceSummary_computesS1BreakdownAndTotals() {
        val reports = listOf(
            FieldServiceReport(
                id = "r1",
                participantId = "p1",
                groupId = 1,
                displayName = "Thandi Dlamini",
                month = 11,
                year = 2026,
                ministry = true,
                bibleStudies = 4,
                hours = "50.50",
                pioneerAux = false,
                remarks = null,
                pioneerStatus = "regular",
                participantActive = true,
            ),
            FieldServiceReport(
                id = "r2",
                participantId = "p2",
                groupId = 1,
                displayName = "Sipho Zulu",
                month = 11,
                year = 2026,
                ministry = true,
                bibleStudies = 2,
                hours = "30",
                pioneerAux = true,
                remarks = null,
                pioneerStatus = "none",
                participantActive = true,
            ),
            FieldServiceReport(
                id = "r3",
                participantId = "p3",
                groupId = 2,
                displayName = "Lindiwe Mkhize",
                month = 11,
                year = 2026,
                ministry = true,
                bibleStudies = 1,
                hours = null,
                pioneerAux = false,
                remarks = null,
                pioneerStatus = "none",
                participantActive = true,
            ),
            FieldServiceReport(
                id = null,
                participantId = "p4",
                groupId = 2,
                displayName = "Jabu Nkosi",
                month = 11,
                year = 2026,
                ministry = false,
                bibleStudies = 0,
                hours = null,
                pioneerAux = false,
                remarks = null,
                pioneerStatus = "none",
                participantActive = true,
            ),
            FieldServiceReport(
                id = "r5",
                participantId = "p5",
                groupId = 2,
                displayName = "Peter Inactive",
                month = 11,
                year = 2026,
                ministry = true,
                bibleStudies = 0,
                hours = "5",
                pioneerAux = false,
                remarks = null,
                pioneerStatus = "none",
                participantActive = false,
            ),
        )

        val summary = fieldServiceSummary(reports)
        assertEquals(4, summary.activeTotal)
        assertEquals(3, summary.reportedCount)
        assertEquals(1, summary.missingCount)
        assertEquals(1, summary.inactiveReportedCount)
        assertEquals(1, summary.regularPioneerCount)
        assertEquals("50.5", formatFieldServiceTotalHours(summary.regularPioneerHours))
        assertEquals(4, summary.regularPioneerStudies)
        assertEquals(1, summary.auxPioneerCount)
        assertEquals("30", formatFieldServiceTotalHours(summary.auxPioneerHours))
        assertEquals(2, summary.auxPioneerStudies)
        assertEquals(2, summary.publisherCount)
        assertEquals(1, summary.publisherStudies)
        assertEquals("85.5", formatFieldServiceTotalHours(summary.totalHours))
        assertEquals(7, summary.totalStudies)
        assertEquals("0", formatFieldServiceTotalHours(BigDecimal.ZERO))
    }

    @Test
    fun emergencyOverview_parsesCanManageEmergencyAndDefaultsFalse() {
        val manager = JsonCodec.emergencyOverview(
            """
            {
              "canManageEmergency": true,
              "groups": [{"id": 1, "label": "Group 1"}],
              "families": [{
                "id": "fam-1",
                "groupId": 1,
                "name": "Ndlovu Household",
                "memberCount": 2,
                "hasRecord": true,
                "hasActiveInvite": false
              }]
            }
            """.trimIndent(),
        )
        assertTrue(manager.canManageEmergency)
        assertEquals(1, manager.families.size)

        val readOnly = JsonCodec.emergencyOverview(
            """
            {
              "groups": [{"id": 1, "label": "Group 1"}],
              "families": []
            }
            """.trimIndent(),
        )
        assertFalse(readOnly.canManageEmergency)
    }

    @Test
    fun emergencyManagementParsersAndEncoders_roundTrip() {
        val participants = JsonCodec.emergencyParticipants(
            """
            {"participants": [{"id": "p1", "groupId": 1, "firstName": "Bongani", "lastName": "Ndlovu", "active": true}]}
            """.trimIndent(),
        )
        assertEquals(1, participants.size)
        assertEquals("Bongani", participants[0].firstName)

        val detail = JsonCodec.emergencyFamilyDetail(
            """
            {
              "id": "fam-1",
              "groupId": 1,
              "name": "Ndlovu Household",
              "notes": "Gate code 1234",
              "members": [{
                "id": "m1",
                "participantId": "p1",
                "firstName": "Bongani",
                "lastName": "Ndlovu",
                "relationship": "head",
                "isPrimaryContact": true,
                "canReportForFamily": true
              }],
              "record": {"id": "rec-1", "source": "admin_manual", "updatedAt": "2026-11-10 09:00:00"},
              "invites": [{"id": "inv-1", "label": "Form", "disabled": false, "maxUses": 1, "useCount": 0}]
            }
            """.trimIndent(),
        )
        assertEquals("Ndlovu Household", detail.name)
        assertEquals(1, detail.members.size)
        assertEquals("rec-1", detail.record?.id)
        assertEquals(1, detail.invites.size)

        val revealed = JsonCodec.emergencyRevealedRecord(
            """
            {
              "id": "rec-1",
              "familyId": "fam-1",
              "groupId": 1,
              "source": "admin_manual",
              "payload": {
                "contactName": "Bongani Ndlovu",
                "contactPhone": "0820001111",
                "currentAddress": {"line1": "10 Main", "city": "Dalton", "country": "South Africa"},
                "emergencyContactName": "Grace Ndlovu",
                "emergencyContactPhone": "0830002222",
                "emergencyAddress": {"line1": "20 Oak", "city": "Riverton", "country": "South Africa"}
              }
            }
            """.trimIndent(),
        )
        assertEquals("Bongani Ndlovu", revealed.payload.contactName)
        assertEquals("Dalton", revealed.payload.currentAddress?.city)

        val invite = JsonCodec.emergencyInviteCreated(
            """
            {"id": "inv-2", "token": "abc", "link": "https://example.test/i/abc", "expiresAt": "2027-01-01 00:00:00", "maxUses": 2}
            """.trimIndent(),
        )
        assertEquals("https://example.test/i/abc", invite.link)
        assertEquals(2, invite.maxUses)

        val reqs = JsonCodec.emergencyDeletionRequests(
            """
            {"requests": [{"id": "del-1", "familyId": "fam-1", "groupId": 1, "status": "pending", "requestedAt": "2026-11-15 12:00:00"}]}
            """.trimIndent(),
        )
        assertEquals(1, reqs.size)

        val reqDetail = JsonCodec.emergencyDeletionRequestDetail(
            """
            {
              "id": "del-1",
              "familyId": "fam-1",
              "groupId": 1,
              "status": "pending",
              "payload": {"requestedBy": "Bongani Ndlovu", "reason": "Moving"}
            }
            """.trimIndent(),
        )
        assertEquals("Moving", reqDetail.payload["reason"])

        val encodedFamily = JSONObject(
            JsonCodec.encodeEmergencyFamilyWrite(
                EmergencyFamilyWriteRequest(
                    groupId = 1,
                    name = "Ndlovu Household",
                    notes = "Notes",
                    members = listOf(EmergencyMemberInput("p1", "head", true, true)),
                ),
            ),
        )
        assertEquals("Ndlovu Household", encodedFamily.getString("name"))
        assertEquals(1, encodedFamily.getJSONArray("members").length())

        val encodedRecord = JSONObject(
            JsonCodec.encodeEmergencyRecordWrite(
                PublisherEmergencyPayload(
                    contactName = "Bongani Ndlovu",
                    contactPhone = "0820001111",
                    currentAddress = EmergencyAddress(line1 = "10 Main", city = "Dalton", country = "South Africa"),
                    emergencyContactName = "Grace",
                    emergencyContactPhone = "083",
                    emergencyAddress = EmergencyAddress(line1 = "20 Oak", city = "Riverton", country = "South Africa"),
                ),
            ),
        )
        assertNotNull(encodedRecord.getJSONObject("payload"))
        assertEquals("0820001111", encodedRecord.getJSONObject("payload").getString("contactPhone"))

        val encodedResolve = JSONObject(JsonCodec.encodeEmergencyDeletionResolve(true))
        assertTrue(encodedResolve.getBoolean("deleteRecord"))
    }
}
