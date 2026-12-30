package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import java.nio.file.Files
import java.nio.file.Path

class MobileContractV2JsonTest {
    @Test
    fun `android parses the shared backend version two fixture`() {
        val fixture = findRepositoryFile("contracts/fixtures/mobile-schedule-v2.json")
        val schedule = JsonCodec.schedule(Files.readString(fixture))
        val week = schedule.weeks.single()
        val parts = week.parts.associateBy { it.id }

        assertEquals(2, schedule.contractVersion)
        assertEquals("Riverside Congregation", schedule.congregationName)
        assertEquals("2030-01-09", schedule.siteToday)
        assertEquals("Africa/Johannesburg", schedule.siteTimezone)
        assertTrue(schedule.canExportPublicTalks)
        assertEquals("Saturday meeting", schedule.terminology.weekendMeetingLabel)
        assertEquals("2030-01-12", week.weekendDate)
        assertTrue(week.circuitVisit)
        assertTrue(week.rescheduled)
        assertEquals(
            listOf(
                "part-chairman",
                "part-opening-comments",
                "part-what-would-you-say",
                "part-middle-song",
                "part-demonstration",
                "part-concluding-comments",
                "part-circuit-service-talk",
                "part-closing-song",
                "part-closing-prayer",
            ),
            week.parts.map { it.id },
        )
        assertFalse(week.parts.any { it.partType == "cbs" })
        assertFalse(parts.getValue("part-opening-comments").assignmentSlots.single().canChange)
        assertEquals(
            "Alex Example",
            parts.getValue("part-opening-comments").assignmentSlots.single().assignment?.displayName,
        )
        assertNull(
            parts.getValue("part-demonstration").assignmentSlots
                .single { it.role == "assistant" }
                .assignment,
        )
        val whatWouldYouSay = parts.getValue("part-what-would-you-say")
        assertEquals("whatWouldYouSay", whatWouldYouSay.partType)
        assertEquals("speaker", whatWouldYouSay.assignmentSlots.single().role)
        assertEquals(
            "participant-chairman",
            whatWouldYouSay.assignmentSlots.single().assignment?.participantId,
        )
        assertTrue(whatWouldYouSay.assignmentSlots.single().canChange)
        assertTrue(whatWouldYouSay.assignmentSlots.single().canClear)
        assertEquals("20:05", parts.getValue("part-concluding-comments").startTimeOverride)
        val serviceTalk = parts.getValue("part-circuit-service-talk")
        assertEquals("Morgan Example", serviceTalk.externalSpeakerName)
        assertEquals("serviceTalk", serviceTalk.circuitVisitRole)
        assertTrue(serviceTalk.assignments.isEmpty())
        assertTrue(serviceTalk.assignmentSlots.isEmpty())
        assertEquals("closingSong", parts.getValue("part-closing-song").circuitVisitRole)
        assertNull(parts.getValue("part-closing-song").songNumber)
        assertEquals(45, parts.getValue("part-middle-song").songNumber)
        val closingPrayer = parts.getValue("part-closing-prayer")
        assertEquals("closingPrayer", closingPrayer.circuitVisitRole)
        assertEquals("prayer", closingPrayer.assignmentSlots.single().role)
        assertEquals(
            "Samuel Example",
            closingPrayer.assignmentSlots.single().assignment?.displayName,
        )
        assertTrue(closingPrayer.assignmentSlots.single().canChange)
        assertTrue(closingPrayer.assignmentSlots.single().canClear)
        assertEquals(
            listOf("concludingComments", "serviceTalk", "closingSong", "closingPrayer"),
            week.parts.takeLast(4).map { it.circuitVisitRole },
        )
        assertEquals(
            "Welcome attendant",
            week.supportAssignments.single().roleLabel,
        )
        assertEquals("both", week.supportAssignments.single().meetingScope)
        val supportCopy = requireNotNull(week.supportCopy)
        assertEquals(listOf("security", "sound"), supportCopy.sections.map { it.key })
        assertEquals(listOf("Security", "Microphones & Sound"), supportCopy.sections.map { it.label })
        assertTrue(supportCopy.sections.first().message.endsWith("*SECURITY*\n- Welcome attendant: Jordan Example"))
        assertTrue(supportCopy.message.contains("*MICROPHONES & SOUND*\n- Sound operator 1: UNASSIGNED"))
        assertEquals(false, supportCopy.complete)
        assertEquals(SupportPolicy(canEdit = true, canClear = true), week.supportPolicy)
        assertEquals(
            "a".repeat(64),
            schedule.serviceAssignments.single().expectedToken,
        )
        assertTrue(schedule.publicTalks.single().actionStateValid)
    }

    @Test
    fun `a week's support policy follows the support roster and fails closed when malformed`() {
        val raw = Files.readString(findRepositoryFile("contracts/fixtures/mobile-schedule-v2.json"))
        fun week(edit: (org.json.JSONObject) -> Unit): MeetingWeek {
            val json = org.json.JSONObject(raw)
            edit(json.getJSONArray("weeks").getJSONObject(0))
            return JsonCodec.schedule(json.toString()).weeks.single()
        }

        // The schedule month is archived and the support month is open: support can still change.
        val scheduleArchived = week {
            it.put("archived", true).put("readOnly", true).put("canEdit", false).put("canClear", false)
                .put("actionReasonCode", "schedule_month_archived")
        }
        assertEquals(false, scheduleArchived.canEdit)
        assertEquals(SupportPolicy(canEdit = true, canClear = true), scheduleArchived.effectiveSupportPolicy)

        // The support month is archived: nothing, with the server's reason.
        val supportArchived = week {
            it.getJSONObject("supportPolicy").put("canEdit", false).put("canClear", false)
                .put("actionReasonCode", "support_month_archived")
                .put("actionReason", "The support roster for this month is archived, so nobody can change it.")
        }
        assertTrue(supportArchived.canEdit)
        assertEquals(
            SupportPolicy(
                canEdit = false,
                canClear = false,
                actionReasonCode = "support_month_archived",
                actionReason = "The support roster for this month is archived, so nobody can change it.",
            ),
            supportArchived.effectiveSupportPolicy,
        )

        // An older plugin sends none: the week's meeting rules decide, as before.
        val older = week { it.remove("supportPolicy") }
        assertNull(older.supportPolicy)
        assertEquals(SupportPolicy(canEdit = true, canClear = true), older.effectiveSupportPolicy)
        val olderArchived = week { it.remove("supportPolicy"); it.put("archived", true).put("canEdit", false) }
        assertEquals(SupportPolicy(canEdit = false, canClear = false), olderArchived.effectiveSupportPolicy)

        // A right that isn't a real JSON boolean, or isn't stated, allows nothing.
        val stringly = week { it.getJSONObject("supportPolicy").put("canEdit", "true") }
        assertEquals(SupportPolicy(canEdit = false, canClear = false), stringly.effectiveSupportPolicy)
        val unstated = week { it.getJSONObject("supportPolicy").remove("canClear") }
        assertEquals(SupportPolicy(canEdit = false, canClear = false), unstated.effectiveSupportPolicy)

        // Each held role says whether it can still take a new name; an older plugin kept every role open.
        fun roleEnabled(edit: (org.json.JSONObject) -> Unit): Boolean =
            week { edit(it.getJSONArray("supportAssignments").getJSONObject(0)) }.supportAssignments.single().roleEnabled
        assertTrue(roleEnabled { })
        assertTrue(roleEnabled { it.remove("roleEnabled") })
        assertFalse(roleEnabled { it.put("roleEnabled", false) })
        assertFalse(roleEnabled { it.put("roleEnabled", "true") })
    }

    @Test
    fun `support copy is optional and a malformed block only hides the copy buttons`() {
        val raw = Files.readString(findRepositoryFile("contracts/fixtures/mobile-schedule-v2.json"))
        fun withSupportCopy(edit: (org.json.JSONObject) -> Unit): Schedule {
            val json = org.json.JSONObject(raw)
            edit(json.getJSONArray("weeks").getJSONObject(0))
            return JsonCodec.schedule(json.toString())
        }

        // An older plugin, or a device that may not copy, sends no block.
        assertNull(withSupportCopy { it.remove("supportCopy") }.weeks.single().supportCopy)
        assertNull(withSupportCopy { it.put("supportCopy", org.json.JSONObject.NULL) }.weeks.single().supportCopy)

        // A malformed block is dropped without failing the schedule.
        val malformed = withSupportCopy { it.getJSONObject("supportCopy").put("message", 7) }
        assertNull(malformed.weeks.single().supportCopy)
        assertEquals(1, malformed.weeks.single().supportAssignments.size)

        // Sections with no configured roles get no button.
        val emptySound = withSupportCopy { week ->
            week.getJSONObject("supportCopy").getJSONArray("sections").getJSONObject(1).put("total", 0)
        }
        assertEquals(listOf("security"), emptySound.weeks.single().supportCopy?.sections?.map { it.key })
    }

    @Test
    fun `external circuit service talk discards contradictory participant actions`() {
        val part = parseSinglePart(
            """
            {
              "id": "part-circuit-service-talk",
              "section": "living",
              "partNumber": 10,
              "title": "Service Talk — title TBD",
              "duration": 30,
              "partType": "talk",
              "songNumber": null,
              "startTimeOverride": null,
              "assignments": [{
                "id": "assignment-hidden-cbs",
                "role": "conductor",
                "participantId": "participant-hidden-cbs",
                "displayName": "Hidden CBS conductor"
              }],
              "assignmentSlots": [{
                "role": "speaker",
                "assignment": null,
                "canChange": true,
                "canClear": false
              }],
              "externalSpeakerName": "Morgan Example",
              "circuitVisitRole": "serviceTalk"
            }
            """.trimIndent(),
        )

        assertEquals("serviceTalk", part.circuitVisitRole)
        assertTrue(part.assignments.isEmpty())
        assertTrue(part.assignmentSlots.isEmpty())
    }

    @Test
    fun `schedule start time override is a strict optional 24 hour time`() {
        fun parseTime(value: String): String? = parseSinglePart(
            """
            {
              "id": "part-concluding-comments",
              "section": "living",
              "partNumber": 9,
              "title": "Concluding Comments",
              "duration": 3,
              "partType": "concludingComments",
              "songNumber": null,
              "startTimeOverride": $value,
              "assignments": [],
              "assignmentSlots": []
            }
            """.trimIndent(),
        ).startTimeOverride

        assertEquals("09:05", parseTime("\" 09:05 \""))
        assertEquals("00:00", parseTime("\"00:00\""))
        assertEquals("23:59", parseTime("\"23:59\""))
        assertNull(parseTime("null"))
        assertNull(parseTime("\"   \""))

        listOf(
            "\"24:00\"",
            "\"12:60\"",
            "\"09:5\"",
            "\"9:05\"",
            "\"09:05:00\"",
            "\"٩:٠٥\"",
            "42",
        ).forEach { value ->
            assertThrows(IllegalArgumentException::class.java) { parseTime(value) }
        }
    }

    @Test
    fun `what would you say uses the authoritative generic speaker slot`() {
        val part = parseSinglePart(
            """
            {
              "id": "part-what-would-you-say",
              "section": "ministry",
              "partNumber": 5,
              "title": "What Would You Say?",
              "duration": 6,
              "partType": "whatWouldYouSay",
              "songNumber": null,
              "startTimeOverride": null,
              "assignments": [],
              "assignmentSlots": [{
                "role": "speaker",
                "assignment": null,
                "canChange": true,
                "canClear": false,
                "actionReasonCode": null,
                "actionReason": null
              }]
            }
            """.trimIndent(),
        )

        assertEquals("whatWouldYouSay", part.partType)
        assertEquals("speaker", part.assignmentSlots.single().role)
        assertTrue(part.assignmentSlots.single().canChange)
        assertFalse(part.assignmentSlots.single().canClear)
    }

    @Test
    fun `congregation name is optional string-only and bounded by unicode characters`() {
        val maximumUnicodeName = "🌍".repeat(160)
        val accepted = JsonCodec.schedule(
            """{"contractVersion":2,"congregationName":"$maximumUnicodeName","from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
        )
        val missing = JsonCodec.schedule(
            """{"contractVersion":2,"from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
        )

        assertEquals(maximumUnicodeName, accepted.congregationName)
        assertNull(missing.congregationName)
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.schedule(
                """{"contractVersion":2,"congregationName":"${"A".repeat(161)}","from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
            )
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.schedule(
                """{"contractVersion":2,"congregationName":42,"from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
            )
        }
    }

    @Test
    fun `schedule timezone is optional but must be a valid bounded zone id`() {
        val accepted = JsonCodec.schedule(
            """{"contractVersion":2,"timezone":"Pacific/Kiritimati","from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
        )
        val missing = JsonCodec.schedule(
            """{"contractVersion":2,"from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
        )

        assertEquals("Pacific/Kiritimati", accepted.siteTimezone)
        assertNull(missing.siteTimezone)
        listOf(
            "\"Not/A-Timezone\"",
            "42",
            "\"${"A".repeat(129)}\"",
        ).forEach { timezone ->
            assertThrows(IllegalArgumentException::class.java) {
                JsonCodec.schedule(
                    """{"contractVersion":2,"timezone":$timezone,"from":"2030-01-01","to":"2030-01-31","weeks":[]}""",
                )
            }
        }
    }

    @Test
    fun `schedule parses version two action policy terminology and empty slots`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "terminology": {
                "midweekMeetingDay": "wednesday",
                "midweekMeetingDayLabel": "Wednesday",
                "midweekMeetingLabel": "Life and Ministry Meeting",
                "weekendMeetingDay": "saturday",
                "weekendMeetingDayLabel": "Saturday",
                "weekendMeetingLabel": "Weekend Meeting",
                "publicTalkLabel": "Bible discourse"
              },
              "supportRoles": {
                "audio": {"label":"Audio desk","enabled":true,"meetingScope":"both"}
              },
              "serviceKinds": {
                "weekday_group_lead": {"label":"Morning group lead","enabled":false}
              },
              "canManagePublicTalks": true,
              "weeks": [{
                "id": "week-1",
                "weekDate": "2030-01-01",
                "bibleReading": "Genesis 1-2",
                "nominalMeetingDate": "2030-01-02",
                "meetingDate": "2030-01-03",
                "weekendDate": "2030-01-05",
                "sundayDate": "2030-01-06",
                "cancelled": false,
                "circuitVisit": true,
                "rescheduled": true,
                "readOnly": false,
                "archived": false,
                "canEdit": true,
                "canClear": true,
                "actionReasonCode": null,
                "actionReason": null,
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
                  }],
                  "assignmentSlots": [{
                    "role": "student",
                    "assignment": {
                      "id": "assignment-1",
                      "role": "student",
                      "participantId": "participant-1",
                      "displayName": "Alex Example"
                    },
                    "canChange": true,
                    "canClear": true,
                    "actionReasonCode": null,
                    "actionReason": null
                  },{
                    "role": "assistant",
                    "assignment": null,
                    "canChange": true,
                    "canClear": false,
                    "actionReasonCode": null,
                    "actionReason": null
                  }]
                }],
                "supportAssignments": [{
                  "id": "support-1",
                  "role": "audio",
                  "roleLabel": "Audio desk",
                  "participantId": "participant-2",
                  "displayName": "Sam Support"
                }]
              }],
              "serviceAssignments": [{
                "id": "service-1",
                "kind": "weekday_group_lead",
                "kindLabel": "Morning group lead",
                "kindEnabled": false,
                "slotKey": "weekday_group_lead:2030-01-03",
                "date": "2030-01-03",
                "groupId": 4,
                "groupLabel": "Group 4",
                "participantId": "participant-3",
                "participantName": "Lee Lead",
                "version": 3,
                "ownerMonth": "2030-01",
                "ownerArchived": true,
                "expectedToken": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                "readOnly": true,
                "canEdit": false,
                "canClear": false,
                "actionReasonCode": "service_schedule_month_archived",
                "actionReason": "This service schedule month is archived.",
                "needsReview": false
              }],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        assertEquals(2, schedule.contractVersion)
        assertEquals("Life and Ministry Meeting", schedule.terminology.midweekMeetingLabel)
        assertEquals("Bible discourse", schedule.terminology.publicTalkLabel)
        assertEquals("Audio desk", schedule.supportRoles.getValue("audio").label)
        assertFalse(schedule.serviceKinds.getValue("weekday_group_lead").enabled)
        assertTrue(schedule.canManagePublicTalks)
        assertTrue(schedule.weeks.single().circuitVisit)
        assertTrue(schedule.weeks.single().rescheduled)
        assertEquals("2030-01-02", schedule.weeks.single().nominalMeetingDate)
        assertEquals("2030-01-05", schedule.weeks.single().weekendDate)
        assertEquals(2, schedule.weeks.single().parts.single().assignmentSlots.size)
        assertNull(schedule.weeks.single().parts.single().assignmentSlots[1].assignment)
        assertTrue(schedule.weeks.single().parts.single().assignmentSlots[1].canChange)
        assertEquals("Audio desk", schedule.weeks.single().supportAssignments.single().roleLabel)
        assertFalse(schedule.serviceAssignments.single().canEdit)
        assertFalse(schedule.serviceAssignments.single().canClear)
        assertTrue(schedule.serviceAssignments.single().readOnly)
        assertEquals("Morning group lead", schedule.serviceAssignments.single().kindLabel)
        assertEquals(
            "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
            schedule.serviceAssignments.single().expectedToken,
        )
    }

    @Test
    fun `candidate response parses reviewed same-week exception metadata`() {
        val token = "b".repeat(64)
        val candidate = JsonCodec.candidates(
            """
            {
              "candidates": [{
                "id": "participant-9",
                "displayName": "Casey Example",
                "workedPreviousWeek": false,
                "groupId": 2,
                "sameWeekConflict": true,
                "sameWeekConflictToken": "$token"
              }]
            }
            """.trimIndent(),
        ).single()

        assertTrue(candidate.sameWeekConflict)
        assertEquals(token, candidate.sameWeekConflictToken)
    }

    @Test
    fun `a new talk's people list each duty and mark the support roster`() {
        val people = JsonCodec.publicTalkPeople(
            """
            {
              "candidates": [{"id": "p-seth", "displayName": "Seth Holloway", "workedPreviousWeek": false, "onSupportRoster": true}],
              "chairmen": [{"id": "p-chair", "displayName": "Carl Chair", "workedPreviousWeek": false, "onSupportRoster": false}],
              "readers": [{"id": "p-reader", "displayName": "Rob Reader", "workedPreviousWeek": false, "onSupportRoster": "true"}]
            }
            """.trimIndent(),
        )
        assertEquals(listOf("p-seth"), people.speakers.map { it.id })
        assertTrue(people.speakers.single().onSupportRoster)
        assertEquals(listOf("p-chair"), people.chairmen.map { it.id })
        assertFalse(people.chairmen.single().onSupportRoster)
        // Only a JSON true marks him; anything else is not trusted.
        assertFalse(people.readers.single().onSupportRoster)
        // An older plugin's candidates carry no flag.
        assertFalse(
            JsonCodec.candidates("""{"candidates": [{"id": "p", "displayName": "P", "workedPreviousWeek": false}]}""")
                .single().onSupportRoster,
        )
    }

    @Test
    fun `malformed same week conflict flag cannot enable an override`() {
        val candidate = JsonCodec.candidates(
            """
            {
              "candidates": [{
                "id": "participant-9",
                "displayName": "Casey Example",
                "workedPreviousWeek": false,
                "sameWeekConflict": "true",
                "sameWeekConflictToken": "${"b".repeat(64)}"
              }]
            }
            """.trimIndent(),
        ).single()

        assertFalse(candidate.sameWeekConflict)
        assertNull(candidate.sameWeekConflictToken)
    }

    @Test
    fun `candidate group id must be a real integer for service actions`() {
        val raw = """
            {
              "candidates": [{
                "id": "participant-9",
                "displayName": "Casey Example",
                "workedPreviousWeek": false,
                "groupId": "2",
                "sameWeekConflict": false
              }]
            }
        """.trimIndent()

        assertNull(JsonCodec.candidates(raw).single().groupId)
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.candidates(raw, requireGroupId = true)
        }
    }

    @Test
    fun `version two service action without state token fails closed for edit and clear`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [],
              "serviceAssignments": [{
                "id": "service-1",
                "kind": "weekday_group_lead",
                "slotKey": "2030-W02",
                "date": "2030-01-07",
                "groupId": 1,
                "groupLabel": "Group One",
                "participantId": "participant-1",
                "participantName": "Alex Example",
                "version": 3,
                "kindEnabled": true,
                "ownerArchived": false,
                "readOnly": false,
                "canEdit": true,
                "canClear": true,
                "needsReview": false
              }],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val assignment = schedule.serviceAssignments.single()
        assertFalse(assignment.canEdit)
        assertFalse(assignment.canClear)
        assertEquals("mobile_contract_state_missing", assignment.actionReasonCode)
        assertNull(assignment.expectedToken)
    }

    @Test
    fun `version two service action with state token but missing policy fails closed`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [],
              "serviceAssignments": [{
                "id": "service-1",
                "kind": "weekday_group_lead",
                "slotKey": "2030-W02",
                "date": "2030-01-07",
                "groupId": 1,
                "groupLabel": "Group One",
                "participantId": "participant-1",
                "participantName": "Alex Example",
                "version": 3,
                "expectedToken": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                "kindEnabled": true,
                "ownerArchived": false,
                "readOnly": false,
                "needsReview": false
              }],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val assignment = schedule.serviceAssignments.single()
        assertFalse(assignment.canEdit)
        assertFalse(assignment.canClear)
        assertEquals("mobile_contract_action_policy_missing", assignment.actionReasonCode)
        assertEquals("a".repeat(64), assignment.expectedToken)
    }

    @Test
    fun `version two null or malformed service policy fails closed`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [],
              "serviceAssignments": [{
                "id": "service-1",
                "kind": "weekday_group_lead",
                "slotKey": "2030-W02",
                "date": "2030-01-07",
                "groupId": 1,
                "groupLabel": "Group One",
                "participantId": "participant-1",
                "participantName": "Alex Example",
                "version": 3,
                "expectedToken": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                "kindEnabled": true,
                "ownerArchived": false,
                "readOnly": false,
                "canEdit": null,
                "canClear": "true",
                "needsReview": false
              }],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val assignment = schedule.serviceAssignments.single()
        assertFalse(assignment.canEdit)
        assertFalse(assignment.canClear)
        assertEquals("mobile_contract_action_policy_missing", assignment.actionReasonCode)
        assertEquals("a".repeat(64), assignment.expectedToken)
    }

    @Test
    fun `version two service state requires real JSON booleans`() {
        listOf(
            Triple("\"false\"", "true", "false"),
            Triple("false", "\"true\"", "false"),
            Triple("false", "true", "\"false\""),
        ).forEach { (readOnly, kindEnabled, ownerArchived) ->
            val schedule = JsonCodec.schedule(
                """
                {
                  "contractVersion": 2,
                  "from": "2030-01-01",
                  "to": "2030-01-31",
                  "weeks": [],
                  "serviceAssignments": [{
                    "id": "service-1",
                    "kind": "weekday_group_lead",
                    "slotKey": "2030-W02",
                    "date": "2030-01-07",
                    "groupId": 1,
                    "groupLabel": "Group One",
                    "participantId": "participant-1",
                    "participantName": "Alex Example",
                    "version": 3,
                    "expectedToken": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                    "readOnly": $readOnly,
                    "kindEnabled": $kindEnabled,
                    "ownerArchived": $ownerArchived,
                    "canEdit": true,
                    "canClear": true,
                    "needsReview": false
                  }],
                  "publicTalks": []
                }
                """.trimIndent(),
            )

            val assignment = schedule.serviceAssignments.single()
            assertFalse(assignment.canEdit)
            assertFalse(assignment.canClear)
            assertEquals("mobile_contract_action_policy_missing", assignment.actionReasonCode)
        }
    }

    @Test
    fun `version two service mutation state requires numeric integer fields`() {
        listOf(
            "\"1\"" to "3",
            "1" to "\"3\"",
            "1" to "3.5",
        ).forEach { (groupId, version) ->
            val schedule = JsonCodec.schedule(
                """
                {
                  "contractVersion": 2,
                  "from": "2030-01-01",
                  "to": "2030-01-31",
                  "weeks": [],
                  "serviceAssignments": [{
                    "id": "service-1",
                    "kind": "weekday_group_lead",
                    "slotKey": "2030-W02",
                    "date": "2030-01-07",
                    "groupId": $groupId,
                    "groupLabel": "Group One",
                    "participantId": "participant-1",
                    "participantName": "Alex Example",
                    "version": $version,
                    "expectedToken": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                    "readOnly": false,
                    "kindEnabled": true,
                    "ownerArchived": false,
                    "canEdit": true,
                    "canClear": true,
                    "needsReview": false
                  }],
                  "publicTalks": []
                }
                """.trimIndent(),
            )

            val assignment = schedule.serviceAssignments.single()
            assertFalse(assignment.canEdit)
            assertFalse(assignment.canClear)
            assertEquals("mobile_contract_action_policy_missing", assignment.actionReasonCode)
        }
    }

    @Test
    fun `malformed or unsupported contract versions are rejected`() {
        listOf("true", "\"2\"", "2.5", "3", "0", "null").forEach { version ->
            assertThrows(IllegalArgumentException::class.java) {
                JsonCodec.schedule(
                    """
                    {
                      "contractVersion": $version,
                      "from": "2030-01-01",
                      "to": "2030-01-31",
                      "weeks": [],
                      "serviceAssignments": [],
                      "publicTalks": []
                    }
                    """.trimIndent(),
                )
            }
        }
    }

    @Test
    fun `absent contract version remains legacy version one`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [],
              "serviceAssignments": [],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        assertEquals(1, schedule.contractVersion)
    }

    @Test
    fun `inconsistent week and slot action flags are normalized against week state`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [
                {
                  "id": "cancelled-week",
                  "weekDate": "JANUARY 7-13",
                  "meetingDate": "2030-01-10",
                  "sundayDate": "2030-01-13",
                  "cancelled": true,
                  "archived": false,
                  "readOnly": false,
                  "canEdit": true,
                  "canClear": true,
                  "rowVersion": "cancelled-version",
                  "parts": [{
                    "id": "cancelled-part",
                    "section": "treasures",
                    "partNumber": 1,
                    "title": "Talk",
                    "duration": 10,
                    "partType": "talk",
                    "songNumber": null,
                    "startTimeOverride": null,
                    "assignments": [],
                    "assignmentSlots": [{
                      "role": "speaker",
                      "assignment": {
                        "id": "cancelled-assignment",
                        "role": "speaker",
                        "participantId": "participant-1",
                        "displayName": "Alex Example"
                      },
                      "canChange": true,
                      "canClear": true
                    }]
                  }]
                },
                {
                  "id": "read-only-week",
                  "weekDate": "JANUARY 14-20",
                  "meetingDate": "2030-01-17",
                  "sundayDate": "2030-01-20",
                  "cancelled": false,
                  "archived": false,
                  "readOnly": true,
                  "canEdit": true,
                  "canClear": true,
                  "rowVersion": "read-only-version",
                  "parts": [{
                    "id": "read-only-part",
                    "section": "treasures",
                    "partNumber": 1,
                    "title": "Talk",
                    "duration": 10,
                    "partType": "talk",
                    "songNumber": null,
                    "startTimeOverride": null,
                    "assignments": [],
                    "assignmentSlots": [{
                      "role": "speaker",
                      "assignment": {
                        "id": "read-only-assignment",
                        "role": "speaker",
                        "participantId": "participant-2",
                        "displayName": "Sam Example"
                      },
                      "canChange": true,
                      "canClear": true
                    }]
                  }]
                },
                {
                  "id": "archived-week",
                  "weekDate": "JANUARY 21-27",
                  "meetingDate": "2030-01-24",
                  "sundayDate": "2030-01-27",
                  "cancelled": false,
                  "archived": true,
                  "readOnly": false,
                  "canEdit": true,
                  "canClear": true,
                  "rowVersion": "archived-version",
                  "parts": [{
                    "id": "archived-part",
                    "section": "treasures",
                    "partNumber": 1,
                    "title": "Talk",
                    "duration": 10,
                    "partType": "talk",
                    "songNumber": null,
                    "startTimeOverride": null,
                    "assignments": [],
                    "assignmentSlots": [{
                      "role": "speaker",
                      "assignment": {
                        "id": "archived-assignment",
                        "role": "speaker",
                        "participantId": "participant-3",
                        "displayName": "Lee Example"
                      },
                      "canChange": true,
                      "canClear": true
                    }]
                  }]
                }
              ],
              "serviceAssignments": [],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val cancelledWeek = schedule.weeks[0]
        val cancelledSlot = cancelledWeek.parts.single().assignmentSlots.single()
        assertFalse(cancelledWeek.canEdit)
        assertTrue(cancelledWeek.canClear)
        assertFalse(cancelledSlot.canChange)
        assertTrue(cancelledSlot.canClear)

        val readOnlyWeek = schedule.weeks[1]
        val readOnlySlot = readOnlyWeek.parts.single().assignmentSlots.single()
        assertFalse(readOnlyWeek.canEdit)
        assertFalse(readOnlyWeek.canClear)
        assertFalse(readOnlySlot.canChange)
        assertFalse(readOnlySlot.canClear)

        val archivedWeek = schedule.weeks[2]
        val archivedSlot = archivedWeek.parts.single().assignmentSlots.single()
        assertTrue(archivedWeek.archived)
        assertFalse(archivedWeek.canEdit)
        assertFalse(archivedWeek.canClear)
        assertFalse(archivedSlot.canChange)
        assertFalse(archivedSlot.canClear)
    }

    @Test
    fun `version two action flags require real JSON booleans`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "canManagePublicTalks": "true",
              "canExportPublicTalks": "true",
              "weeks": [{
                "id": "week-1",
                "weekDate": "JANUARY 7-13",
                "meetingDate": "2030-01-10",
                "sundayDate": "2030-01-13",
                "cancelled": false,
                "archived": false,
                "readOnly": false,
                "canEdit": "true",
                "canClear": "true",
                "rowVersion": "week-version",
                "parts": [{
                  "id": "part-1",
                  "section": "treasures",
                  "partNumber": 1,
                  "title": "Talk",
                  "duration": 10,
                  "partType": "talk",
                  "songNumber": null,
                  "startTimeOverride": null,
                  "assignments": [],
                  "assignmentSlots": [{
                    "role": "speaker",
                    "assignment": {
                      "id": "assignment-1",
                      "role": "speaker",
                      "participantId": "participant-1",
                      "displayName": "Alex Example"
                    },
                    "canChange": "true",
                    "canClear": "true"
                  }]
                }]
              }],
              "serviceAssignments": [],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val week = schedule.weeks.single()
        val slot = week.parts.single().assignmentSlots.single()
        assertFalse(schedule.canManagePublicTalks)
        assertFalse(schedule.canExportPublicTalks)
        assertFalse(week.canEdit)
        assertFalse(week.canClear)
        assertFalse(slot.canChange)
        assertFalse(slot.canClear)
    }

    @Test
    fun `version two week state requires real JSON booleans`() {
        listOf(
            Triple("\"false\"", "false", "false"),
            Triple("false", "\"false\"", "false"),
            Triple("false", "false", "\"false\""),
        ).forEach { (cancelled, readOnly, archived) ->
            val schedule = JsonCodec.schedule(
                """
                {
                  "contractVersion": 2,
                  "from": "2030-01-01",
                  "to": "2030-01-31",
                  "weeks": [{
                    "id": "week-1",
                    "weekDate": "JANUARY 7-13",
                    "meetingDate": "2030-01-10",
                    "sundayDate": "2030-01-13",
                    "cancelled": $cancelled,
                    "readOnly": $readOnly,
                    "archived": $archived,
                    "canEdit": true,
                    "canClear": true,
                    "rowVersion": "week-version",
                    "parts": [{
                      "id": "part-1",
                      "section": "treasures",
                      "partNumber": 1,
                      "title": "Talk",
                      "duration": 10,
                      "partType": "talk",
                      "songNumber": null,
                      "startTimeOverride": null,
                      "assignments": [],
                      "assignmentSlots": [{
                        "role": "speaker",
                        "assignment": {
                          "id": "assignment-1",
                          "role": "speaker",
                          "participantId": "participant-1",
                          "displayName": "Alex Example"
                        },
                        "canChange": true,
                        "canClear": true
                      }]
                    }]
                  }],
                  "serviceAssignments": [],
                  "publicTalks": []
                }
                """.trimIndent(),
            )

            val week = schedule.weeks.single()
            val slot = week.parts.single().assignmentSlots.single()
            assertFalse(week.canEdit)
            assertFalse(week.canClear)
            assertFalse(slot.canChange)
            assertFalse(slot.canClear)
        }
    }

    @Test
    fun `version two public talk action state is strict and fail closed`() {
        listOf(
            Triple("\"true\"", "\"planned\"", "4"),
            Triple("true", "\"unexpected\"", "4"),
            Triple("true", "\"invited\"", "4"),
            Triple("true", "\"confirmed\"", "4"),
            Triple("true", "\"planned\"", "\"4\""),
            Triple("true", "null", "4"),
        ).forEach { (isLocal, status, rowVersion) ->
            val schedule = JsonCodec.schedule(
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
                    "talkNumber": 12,
                    "title": "A Hope for the Future",
                    "speakerName": "Alex Example",
                    "isLocal": $isLocal,
                    "speakerParticipantId": "participant-1",
                    "chairmanParticipantId": null,
                    "chairmanName": null,
                    "watchtowerReaderParticipantId": null,
                    "watchtowerReaderName": null,
                    "songNumber": 32,
                    "status": $status,
                    "rowVersion": $rowVersion
                  }]
                }
                """.trimIndent(),
            )

            assertFalse(schedule.publicTalks.single().actionStateValid)
        }
    }

    @Test
    fun `service action flags are normalized against read only without requiring participant`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [],
              "serviceAssignments": [
                {
                  "id": "read-only-service",
                  "kind": "cart_group",
                  "slotKey": "cart_group:2030-01-07",
                  "date": "2030-01-07",
                  "groupId": 1,
                  "groupLabel": "Group One",
                  "participantId": "participant-1",
                  "participantName": "Alex Example",
                  "version": 3,
                  "expectedToken": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                  "kindEnabled": true,
                  "ownerArchived": false,
                  "readOnly": true,
                  "canEdit": true,
                  "canClear": true,
                  "needsReview": false
                },
                {
                  "id": "empty-cart-group",
                  "kind": "cart_group",
                  "slotKey": "cart_group:2030-01-08",
                  "date": "2030-01-08",
                  "groupId": 2,
                  "groupLabel": "Group Two",
                  "participantId": null,
                  "participantName": null,
                  "version": 1,
                  "expectedToken": "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb",
                  "kindEnabled": true,
                  "ownerArchived": false,
                  "readOnly": false,
                  "canEdit": true,
                  "canClear": true,
                  "needsReview": false
                },
                {
                  "id": "archived-service",
                  "kind": "cart_group",
                  "slotKey": "cart_group:2030-01-09",
                  "date": "2030-01-09",
                  "groupId": 3,
                  "groupLabel": "Group Three",
                  "participantId": null,
                  "participantName": null,
                  "version": 1,
                  "expectedToken": "cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc",
                  "kindEnabled": true,
                  "ownerArchived": true,
                  "readOnly": false,
                  "canEdit": true,
                  "canClear": true,
                  "needsReview": false
                },
                {
                  "id": "disabled-service",
                  "kind": "weekday_group_lead",
                  "slotKey": "weekday_group_lead:2030-01-10",
                  "date": "2030-01-10",
                  "groupId": 4,
                  "groupLabel": "Group Four",
                  "participantId": "participant-4",
                  "participantName": "Lee Example",
                  "version": 1,
                  "expectedToken": "dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd",
                  "kindEnabled": false,
                  "ownerArchived": false,
                  "readOnly": false,
                  "canEdit": true,
                  "canClear": true,
                  "needsReview": false
                }
              ],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val readOnlyAssignment = schedule.serviceAssignments[0]
        assertFalse(readOnlyAssignment.canEdit)
        assertFalse(readOnlyAssignment.canClear)

        val emptyCartGroup = schedule.serviceAssignments[1]
        assertNull(emptyCartGroup.participantId)
        assertTrue(emptyCartGroup.canEdit)
        assertTrue(emptyCartGroup.canClear)

        val archivedAssignment = schedule.serviceAssignments[2]
        assertTrue(archivedAssignment.ownerArchived)
        assertFalse(archivedAssignment.canEdit)
        assertFalse(archivedAssignment.canClear)

        val disabledAssignment = schedule.serviceAssignments[3]
        assertFalse(disabledAssignment.kindEnabled)
        assertFalse(disabledAssignment.canEdit)
        assertTrue(disabledAssignment.canClear)
    }

    @Test
    fun `version two part without explicit slots remains display only`() {
        val schedule = JsonCodec.schedule(
            """
            {
              "contractVersion": 2,
              "from": "2030-01-01",
              "to": "2030-01-31",
              "weeks": [{
                "id": "week-1",
                "weekDate": "JANUARY 7-13",
                "meetingDate": "2030-01-10",
                "sundayDate": "2030-01-13",
                "cancelled": false,
                "archived": false,
                "readOnly": false,
                "canEdit": true,
                "canClear": true,
                "rowVersion": "version",
                "parts": [{
                  "id": "part-1",
                  "section": "treasures",
                  "partNumber": 1,
                  "title": "Talk",
                  "duration": 10,
                  "partType": "talk",
                  "songNumber": null,
                  "startTimeOverride": null,
                  "assignments": [{
                    "id": "assignment-1",
                    "role": "speaker",
                    "participantId": "participant-1",
                    "displayName": "Alex Example"
                  }]
                }]
              }],
              "serviceAssignments": [],
              "publicTalks": []
            }
            """.trimIndent(),
        )

        val slot = schedule.weeks.single().parts.single().assignmentSlots.single()
        assertEquals("Alex Example", slot.assignment?.displayName)
        assertFalse(slot.canChange)
        assertFalse(slot.canClear)
        assertEquals("mobile_contract_slots_missing", slot.actionReasonCode)
    }

    @Test
    fun `malformed or missing conflict token fails closed`() {
        listOf("\"not-a-valid-token\"", "null").forEach { token ->
            assertThrows(IllegalArgumentException::class.java) {
                JsonCodec.candidates(
                    """
                    {"candidates":[{
                      "id":"participant-9",
                      "displayName":"Casey Example",
                      "workedPreviousWeek":false,
                      "sameWeekConflict":true,
                      "sameWeekConflictToken":$token
                    }]}
                    """.trimIndent(),
                )
            }
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }

    private fun parseSinglePart(part: String): MeetingPart = JsonCodec.schedule(
        """
        {
          "contractVersion": 2,
          "from": "2030-01-01",
          "to": "2030-01-31",
          "weeks": [{
            "id": "week-1",
            "weekDate": "JANUARY 7-13",
            "meetingDate": "2030-01-10",
            "sundayDate": "2030-01-13",
            "cancelled": false,
            "archived": false,
            "readOnly": false,
            "canEdit": true,
            "canClear": true,
            "rowVersion": "week-version",
            "parts": [$part]
          }],
          "serviceAssignments": [],
          "publicTalks": []
        }
        """.trimIndent(),
    ).weeks.single().parts.single()
}
