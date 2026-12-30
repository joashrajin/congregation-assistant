package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.screens.memberLabel

class JsonCodecCompatibilityTest {
    @Test
    fun `profile is bound to the expected device and mode`() {
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile(
                profileJson(deviceId = "different-device"),
                expectedDeviceId = "device-1",
                expectedMode = DeviceMode.ADMIN,
                allowedScopes = listOf("schedule:read"),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile(
                profileJson(mode = "participant"),
                expectedDeviceId = "device-1",
                expectedMode = DeviceMode.ADMIN,
                allowedScopes = listOf("schedule:read"),
            )
        }
    }

    @Test
    fun `profile cannot expand or duplicate session scopes`() {
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile(
                profileJson(scopes = """["schedule:read","schedule:swap"]"""),
                expectedDeviceId = "device-1",
                expectedMode = DeviceMode.ADMIN,
                allowedScopes = listOf("schedule:read"),
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile(
                profileJson(scopes = """["schedule:read","schedule:read"]"""),
                expectedDeviceId = "device-1",
                expectedMode = DeviceMode.ADMIN,
                allowedScopes = listOf("schedule:read"),
            )
        }
    }

    @Test
    fun `schedule parses meeting support service and public talk records`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [{
                "id": "week-1",
                "weekDate": "2030-01-01",
                "bibleReading": "Genesis 1-2",
                "meetingDate": "2030-01-02",
                "sundayDate": "2030-01-06",
                "cancelled": false,
                "rowVersion": "week-version",
                "parts": [{
                  "id": "part-1",
                  "section": "treasures",
                  "partNumber": 1,
                  "title": "Treasures from God's Word",
                  "duration": 10,
                  "partType": "talk",
                  "songNumber": null,
                  "startTimeOverride": null,
                  "assignments": [{
                    "id": "assignment-1",
                    "role": "student",
                    "participantId": "participant-1",
                    "displayName": "Alex Example"
                  }]
                }],
                "supportAssignments": [{
                  "id": "support-1",
                  "role": "audio",
                  "participantId": "participant-2",
                  "displayName": "Sam Support"
                }]
              }],
              "serviceAssignments": [{
                "id": "service-1",
                "kind": "weekday_group_lead",
                "slotKey": "weekday_group_lead:2030-01-03",
                "date": "2030-01-03",
                "groupId": 4,
                "groupLabel": "Group 4",
                "participantId": "participant-3",
                "participantName": "Lee Lead",
                "version": 3,
                "canEdit": false,
                "needsReview": false
              }],
              "publicTalks": [{
                "id": "talk-1",
                "date": "2030-01-06",
                "talkNumber": 12,
                "title": "A Public Talk",
                "speakerName": "Pat Speaker",
                "isLocal": true,
                "speakerParticipantId": "participant-4",
                "chairmanParticipantId": "participant-5",
                "chairmanName": "Chris Chairman",
                "watchtowerReaderParticipantId": null,
                "watchtowerReaderName": null,
                "songNumber": 45,
                "status": "planned",
                "rowVersion": 7
              }]
            }
            """.trimIndent(),
        )

        assertEquals("Sam Support", schedule.weeks.single().supportAssignments.single().displayName)
        assertEquals(3, schedule.serviceAssignments.single().version)
        assertFalse(schedule.serviceAssignments.single().canEdit)
        assertFalse(schedule.serviceAssignments.single().needsReview)
        assertEquals("Pat Speaker", schedule.publicTalks.single().speakerName)
        assertEquals(7, schedule.publicTalks.single().rowVersion)
        assertNull(schedule.publicTalks.single().watchtowerReaderParticipantId)
    }

    @Test
    fun `my assignments aggregates every merged scheduling feature`() {
        val assignments = JsonCodec.ownAssignments(
            """
            {
              "from": "2030-01-01",
              "to": "2030-01-31",
              "assignments": [],
              "supportAssignments": [{
                "assignmentId": "support-1",
                "weekId": "week-1",
                "meetingDate": "2030-01-02",
                "sundayDate": "2030-01-06",
                "cancelled": false,
                "role": "audio"
              }],
              "serviceAssignments": [{
                "id": "service-1",
                "kind": "cart_group",
                "slotKey": "cart_group:2030-01-05",
                "date": "2030-01-05",
                "groupId": 4,
                "groupLabel": "Group 4",
                "participantId": null,
                "participantName": null,
                "version": 1,
                "needsReview": false
              }],
              "publicTalkAssignments": [{
                "talkId": "talk-1",
                "date": "2030-01-06",
                "talkNumber": 12,
                "title": "A Public Talk",
                "status": "planned",
                "role": "chairman"
              }]
            }
            """.trimIndent(),
        )

        assertEquals("audio", assignments.supportAssignments.single().role)
        assertEquals("Group 4", assignments.serviceAssignments.single().groupLabel)
        assertTrue(assignments.serviceAssignments.single().canEdit)
        assertEquals("chairman", assignments.publicTalkAssignments.single().role)
    }

    @Test
    fun `additive fields remain compatible with the earlier mobile response`() {
        val schedule = JsonCodec.schedule(
            """{"from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
        )
        val siteDatedSchedule = JsonCodec.schedule(
            """
            {
              "from": "2030-01-01",
              "to": "2030-01-31",
              "today": "2030-01-09",
              "timezone": "Africa/Johannesburg",
              "weeks": []
            }
            """.trimIndent(),
        )
        val assignments = JsonCodec.ownAssignments(
            """{"from":"2030-01-01","to":"2030-01-31","assignments":[]}""",
        )

        assertTrue(schedule.serviceAssignments.isEmpty())
        assertTrue(schedule.publicTalks.isEmpty())
        assertTrue(assignments.supportAssignments.isEmpty())
        assertTrue(assignments.serviceAssignments.isEmpty())
        assertTrue(assignments.publicTalkAssignments.isEmpty())
        assertEquals(1, schedule.contractVersion)
        assertEquals("Midweek meeting", schedule.terminology.midweekMeetingLabel)
        assertEquals(null, schedule.siteToday)
        assertEquals(null, schedule.siteTimezone)
        assertEquals(null, schedule.congregationName)
        assertEquals("2030-01-09", siteDatedSchedule.siteToday)
        assertEquals("Africa/Johannesburg", siteDatedSchedule.siteTimezone)
    }

    @Test
    fun `profile role fields are optional and validated`() {        val base = JsonCodec.profile(profileJson())
        assertNull(base.wpRole)
        assertNull(base.wpRoleLabel)
        assertFalse(base.isAdministrator)
        assertEquals(AppRole.UNKNOWN, base.appRole)

        val coordinator = JsonCodec.profile(
            profileJson(extra = ""","wpRole":"clm_coordinator","wpRoleLabel":"Coordinator","isAdministrator":false"""),
        )
        assertEquals("clm_coordinator", coordinator.wpRole)
        assertEquals(AppRole.COORDINATOR, coordinator.appRole)

        val admin = JsonCodec.profile(
            profileJson(extra = ""","wpRole":null,"wpRoleLabel":null,"isAdministrator":true"""),
        )
        assertEquals(AppRole.ADMINISTRATOR, admin.appRole)

        val futureRole = JsonCodec.profile(
            profileJson(extra = ""","wpRole":"clm_future_role","wpRoleLabel":"Future Role","isAdministrator":false"""),
        )
        assertNull(futureRole.wpRole)
        assertEquals(AppRole.UNKNOWN, futureRole.appRole)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.profile(profileJson(extra = ""","wpRole":42,"isAdministrator":false"""))
        }
    }

    @Test
    fun `field service month parses roster reports and save results`() {
        val month = JsonCodec.fieldServiceMonth(
            """
            {
              "month": 7,
              "year": 2030,
              "reports": [{
                "id": "report-1",
                "participantId": "participant-1",
                "groupId": 7,
                "participant": {"firstName": "Alex", "lastName": "Example"},
                "month": 7,
                "year": 2030,
                "ministry": true,
                "bibleStudies": 2,
                "hours": 8.5,
                "pioneerAux": false,
                "remarks": "Evening witnessing",
                "pioneerStatus": "regular",
                "createdAt": null,
                "updatedAt": null
              }, {
                "id": null,
                "participantId": "participant-2",
                "groupId": 7,
                "participant": {"firstName": "Sam", "lastName": "No report"},
                "month": 7,
                "year": 2030,
                "ministry": false,
                "bibleStudies": 0,
                "hours": null,
                "pioneerAux": false,
                "remarks": null,
                "participantActive": false,
                "createdAt": null,
                "updatedAt": null
              }]
            }
            """.trimIndent(),
        )
        assertEquals(7, month.month)
        assertEquals(2030, month.year)
        assertEquals(2, month.reports.size)
        assertEquals("Alex Example", month.reports[0].displayName)
        assertEquals("8.5", month.reports[0].hours)
        assertEquals(null, month.reports[1].id)
        // Pioneer status decides whether Hours is offered; an older plugin sends none.
        assertEquals("regular", month.reports[0].pioneerStatus)
        assertEquals(null, month.reports[1].pioneerStatus)
        assertTrue(month.reports[0].participantActive)
        assertFalse(month.reports[1].participantActive)

        val result = JsonCodec.fieldServiceSaveResult("""{"saved": 2, "cleared": 1}""")
        assertEquals(2, result.saved)
        assertEquals(1, result.cleared)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceMonth("""{"month": 13, "year": 2030, "reports": []}""")
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceMonth(
                """
                {
                  "month": 7,
                  "year": 2030,
                  "reports": [{
                    "id": null,
                    "participantId": "participant-1",
                    "groupId": 7,
                    "participant": {"firstName": "Alex", "lastName": "Example"},
                    "month": 7,
                    "year": 2030,
                    "ministry": false,
                    "bibleStudies": 0,
                    "hours": null,
                    "pioneerAux": false,
                    "remarks": null,
                    "participantActive": "false"
                  }]
                }
                """.trimIndent(),
            )
        }
        // An older plugin sends no group labels or own publisher.
        assertEquals(emptyList<TerritoryGroup>(), month.groups)
        assertEquals(null, month.ownParticipantId)
        assertEquals(null, month.ownGroupId)
    }

    @Test
    fun `emergency contacts carry names, a relationship, and phone numbers only`() {
        val contacts = JsonCodec.emergencyContacts(
            """{"familyId": "family-1", "familyName": "Moyo family",
               "household": {"name": "Ruth Moyo", "phone": "+27 82 000 0000"},
               "emergency": {"name": "Thabo Moyo", "phone": "082 111 1111", "relationship": "Brother"},
               "updatedAt": "2030-03-01 08:00:00"}""",
            expectedFamilyId = "family-1",
        )
        assertEquals("Moyo family", contacts.familyName)
        assertEquals(EmergencyContact("Ruth Moyo", "+27 82 000 0000"), contacts.household)
        assertEquals(EmergencyContact("Thabo Moyo", "082 111 1111", "Brother"), contacts.emergency)

        val none = JsonCodec.emergencyContacts(
            """{"familyId": "family-1", "familyName": "Moyo family", "household": null, "emergency": null}""",
            expectedFamilyId = "family-1",
        )
        assertEquals(null, none.household)
        assertEquals(null, none.emergency)

        // A number without a name, or a name without a number, still helps.
        assertEquals(
            EmergencyContact(null, "082 111 1111", null),
            JsonCodec.emergencyContacts(
                """{"familyId": "family-1", "familyName": "Moyo", "household": null,
                   "emergency": {"name": "", "phone": "082 111 1111", "relationship": null}}""",
                expectedFamilyId = "family-1",
            ).emergency,
        )

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.emergencyContacts(
                """{"familyId": "family-2", "familyName": "Other", "household": null, "emergency": null}""",
                expectedFamilyId = "family-1",
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.emergencyContacts(
                """{"familyId": "family-1", "familyName": "Moyo", "household": {"name": "", "phone": ""}, "emergency": null}""",
                expectedFamilyId = "family-1",
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.emergencyContacts(
                """{"familyId": "family-1", "familyName": "Moyo", "household": {"name": "Ruth\nMoyo", "phone": "1"}, "emergency": null}""",
                expectedFamilyId = "family-1",
            )
        }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.validateEmergencyFamilyId("../family") }
    }

    @Test
    fun `field service month says which publisher and group the phone belongs to`() {
        val month = JsonCodec.fieldServiceMonth(
            """{"month": 7, "year": 2030, "reports": [],
               "groups": [{"id": 7, "label": "North"}, {"id": 9, "label": "South"}],
               "ownParticipantId": "participant-1", "ownGroupId": 7}""",
        )
        assertEquals(listOf(TerritoryGroup(7, "North"), TerritoryGroup(9, "South")), month.groups)
        assertEquals("participant-1", month.ownParticipantId)
        assertEquals(7, month.ownGroupId)

        val unlinked = JsonCodec.fieldServiceMonth(
            """{"month": 7, "year": 2030, "reports": [], "ownParticipantId": null, "ownGroupId": null}""",
        )
        assertEquals(null, unlinked.ownParticipantId)
        assertEquals(null, unlinked.ownGroupId)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceMonth("""{"month": 7, "year": 2030, "reports": [], "ownGroupId": 0}""")
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.fieldServiceMonth("""{"month": 7, "year": 2030, "reports": [], "ownParticipantId": "../x"}""")
        }
    }

    @Test
    fun `territory requests parse specific and open cards with status validation`() {
        val requests = JsonCodec.territoryRequests(
            """
            {
              "groups": [{"id": 7, "label": "Group 7"}],
              "requests": [{
                "id": "request-1",
                "territoryId": "territory-7",
                "territoryNumber": 14,
                "territoryLocality": "North",
                "groupId": 7,
                "status": "open",
                "note": "Please",
                "createdAt": "2030-01-01 00:00:00",
                "updatedAt": "2030-01-01 00:00:00",
                "resolvedAt": null
              }, {
                "id": "request-2",
                "territoryId": null,
                "territoryNumber": null,
                "territoryLocality": null,
                "groupId": 7,
                "status": "approved",
                "note": null,
                "createdAt": "2030-01-01 00:00:00",
                "updatedAt": "2030-01-02 00:00:00",
                "resolvedAt": "2030-01-02 00:00:00"
              }]
            }
            """.trimIndent(),
        )
        // The groups envelope is parsed by territoryRequestList.
        val listed = JsonCodec.territoryRequestList(
            """
            {
              "groups": [{"id": 7, "label": "Group 7"}],
              "requests": [{
                "id": "request-1",
                "territoryId": "territory-7",
                "territoryNumber": 14,
                "territoryLocality": "North",
                "groupId": 7,
                "status": "open",
                "note": "Please",
                "createdAt": "2030-01-01 00:00:00",
                "updatedAt": "2030-01-01 00:00:00",
                "resolvedAt": null
              }]
            }
            """.trimIndent(),
        )
        assertEquals(1, listed.groups.size)
        assertEquals(7, listed.groups[0].id)
        assertEquals(2, requests.size)
        assertEquals("open", requests[0].status)
        assertEquals(null, requests[1].territoryId)

        val created = JsonCodec.createdTerritoryRequest(
            """{"request": {
                "id": "request-9",
                "territoryId": null,
                "territoryNumber": null,
                "territoryLocality": null,
                "groupId": 7,
                "status": "open",
                "note": null,
                "createdAt": "2030-01-01 00:00:00",
                "updatedAt": "2030-01-01 00:00:00",
                "resolvedAt": null
            }}""".trimIndent(),
        )
        assertEquals("request-9", created.id)

        val completed = JsonCodec.completedTerritoryAssignment(
            """{"assignment": {
                "id": "assignment-7",
                "territoryId": "territory-7",
                "dateCompleted": "2030-05-01"
            }}""".trimIndent(),
        )
        assertEquals("2030-05-01", completed.dateCompleted)

        val approved = JsonCodec.approvedTerritoryAssignment(
            """{"assignment": {
                "id": "assignment-8",
                "territoryId": "territory-8",
                "groupId": 7,
                "dateAssigned": "2030-06-01"
            }}""".trimIndent(),
        )
        assertEquals("assignment-8", approved.id)
        assertEquals("territory-8", approved.territoryId)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.territoryRequests(
                """{"requests": [{
                    "id": "request-x",
                    "territoryId": null,
                    "territoryNumber": null,
                    "territoryLocality": null,
                    "groupId": 7,
                    "status": "pending",
                    "note": null,
                    "createdAt": "2030-01-01 00:00:00",
                    "updatedAt": "2030-01-01 00:00:00",
                    "resolvedAt": null
                }]}""".trimIndent(),
            )
        }
    }

    @Test
    fun `directory and emergency payloads parse with validation`() {
        val directory = JsonCodec.directory(
            """
            {
              "groups": [{"id": 7, "label": "Group 7"}],
              "participants": [{
                "id": "participant-1",
                "groupId": 7,
                "firstName": "Alex",
                "lastName": "Example",
                "gender": "male",
                "active": true
              }]
            }
            """.trimIndent(),
        )
        assertEquals(1, directory.groups.size)
        assertEquals(1, directory.entries.size)
        assertEquals("Alex Example", directory.entries[0].displayName)

        val overview = JsonCodec.emergencyOverview(
            """
            {
              "groups": [{"id": 7, "label": "Group 7"}],
              "families": [{
                "id": "family-1",
                "groupId": 7,
                "name": "Example Household",
                "memberCount": 3,
                "hasRecord": true,
                "recordUpdatedAt": null,
                "hasActiveInvite": false,
                "createdAt": "2030-01-01 00:00:00",
                "updatedAt": "2030-01-01 00:00:00"
              }]
            }
            """.trimIndent(),
        )
        assertEquals(1, overview.families.size)
        assertEquals("Example Household", overview.families[0].name)
        assertTrue(overview.families[0].hasRecord)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.directory("""{"participants": [{"id": "", "groupId": 0}]}""")
        }
        assertEquals("2 members", memberLabel(2))
        assertEquals("1 member", memberLabel(1))
    }

    @Test
    fun `saved participant parses the minimal projection`() {
        val saved = JsonCodec.savedParticipant(
            """{"participant": {
                "id": "person-1",
                "groupId": 7,
                "displayName": "Alex Example"
            }}""".trimIndent(),
        )
        assertEquals("person-1", saved.id)
        assertEquals(7, saved.groupId)
        assertEquals("Alex Example", saved.displayName)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.savedParticipant("""{"participant": {"id": "", "groupId": 0}}""")
        }
    }

    @Test
    fun `directory entries keep separate names, and gender stays in WordPress`() {
        // A plugin still sends gender for older apps' edits; this app neither keeps nor sends it.
        val directory = JsonCodec.directory(
            """{"groups":[],"participants":[""" +
                """{"id":"p-1","groupId":1,"firstName":"Mary Ann","lastName":"Smith","gender":"F"},""" +
                """{"id":"p-2","groupId":1,"firstName":"Alex","lastName":"Example"}]}""",
        )
        val mary = directory.entries.first()
        assertEquals("Mary Ann", mary.firstName)
        assertEquals("Smith", mary.lastName)
        assertEquals("Mary Ann Smith", mary.displayName)
        assertEquals(DirectoryEntry("p-1", 1, "Mary Ann Smith", "Mary Ann", "Smith"), mary)
        assertEquals("Alex Example", directory.entries.last().displayName)
    }

    private fun profileJson(
        deviceId: String = "device-1",
        mode: String = "admin",
        scopes: String = """["schedule:read"]""",
        extra: String = "",
    ): String = """
        {
          "deviceId": "$deviceId",
          "mode": "$mode",
          "scopes": $scopes,
          "participant": {
            "participantId": "participant-1",
            "displayName": "Alex Example"
          },
          "accessExpiresAt": "2030-01-01 00:30:00",
          "refreshExpiresAt": "2030-01-31 00:15:00"$extra
        }
    """.trimIndent()
}
