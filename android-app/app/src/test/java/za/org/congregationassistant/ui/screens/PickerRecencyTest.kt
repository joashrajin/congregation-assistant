package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec

class PickerRecencyTest {
    @Test
    fun parsesAdditiveWeekendAndSupportRecencyAndFormatsLabelsMatchingWeb() {
        val raw = """
            {
              "candidates": [
                {
                  "id": "p-never",
                  "displayName": "Dan Delta",
                  "workedPreviousWeek": false,
                  "onSupportRoster": false,
                  "lastAssignedDate": null,
                  "lastAssignedForRole": null,
                  "recentCount": 0
                },
                {
                  "id": "p-older",
                  "displayName": "Ben Beta",
                  "workedPreviousWeek": false,
                  "onSupportRoster": true,
                  "lastAssignedDate": "2026-01-12",
                  "lastAssignedForRole": "2026-01-04",
                  "recentCount": 2
                },
                {
                  "id": "p-conductor",
                  "displayName": "Carl Charlie",
                  "workedPreviousWeek": false,
                  "conductsWatchtower": true,
                  "lastAssignedDate": "2026-02-01",
                  "lastAssignedForRole": "2026-02-01",
                  "recentCount": 1
                }
              ]
            }
        """.trimIndent()

        val candidates = JsonCodec.candidates(raw)
        assertEquals(listOf("Not assigned in the last 6 months (0 recent)"), candidateHistoryLines(candidates[0]))
        assertEquals(
            listOf(
                "Last assigned: 12 Jan 2026 (2 recent)",
                "Last in this role: 4 Jan 2026",
            ),
            candidateHistoryLines(candidates[1]),
        )
        assertEquals(
            "On the support roster this Sunday. Last assigned: 12 Jan 2026 (2 recent). Last in this role: 4 Jan 2026",
            talkCandidateNote(candidates[1]),
        )
        assertEquals(listOf("Last assigned: 1 Feb 2026 (1 recent)"), candidateHistoryLines(candidates[2]))
        assertEquals("Conducts the Watchtower study that day", candidates[2].blockedReason)
        assertEquals(
            "Conducts the Watchtower study that day. Last assigned: 1 Feb 2026 (1 recent)",
            talkCandidateNote(candidates[2]),
        )
        assertEquals("The dates and recent counts go back six months.", candidateHistoryHelp(candidates))
    }

    @Test
    fun olderResponsesWithoutRecencyFieldsAndMalformedValuesDefaultCleanly() {
        val legacy = JsonCodec.candidates(
            """{"candidates":[{"id":"p-1","displayName":"Legacy Brother","workedPreviousWeek":false}]}""",
        )
        assertNull(legacy.single().history)
        assertEquals(emptyList<String>(), candidateHistoryLines(legacy.single()))
        assertNull(candidateHistoryHelp(legacy))

        val malformed = JsonCodec.candidates(
            """{"candidates":[{"id":"p-2","displayName":"Malformed Brother","lastAssignedDate":"soon","recentCount":-3}]}""",
        )
        assertEquals(listOf("Not assigned in the last 6 months (0 recent)"), candidateHistoryLines(malformed.single()))
    }
}
