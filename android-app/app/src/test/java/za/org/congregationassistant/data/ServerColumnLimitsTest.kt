package za.org.congregationassistant.data

import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test

/**
 * The phone must accept every value the server can legitimately store, so each text field
 * that the server fills straight from a database column is parsed here at the column's full
 * width. The widths come from `Installer.php`; `ServerColumnLimitsContractTest` (PHP) checks
 * them against the schema so a widened column cannot silently outgrow the phone again.
 */
class ServerColumnLimitsTest {
    @Test
    fun `a territory card holder name that fills its varchar(190) column parses`() {
        val name = "H".repeat(190)
        val listed = JsonCodec.territoryRequestList(
            """{"groups": [{"id": 7, "label": "Group 7"}], "requests": [], "cards": [{
                "territoryId": "territory-1", "territoryNumber": 1, "territoryLocality": null,
                "groupId": 7, "requestPending": false,
                "holder": {"type": "overseer", "name": "$name", "since": "2030-08-03", "isYou": false}
            }]}""",
        )
        assertEquals(name, listed.cards.single().holder?.name)

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.territoryRequestList(
                """{"groups": [], "requests": [], "cards": [{
                    "territoryId": "territory-1", "territoryNumber": 1, "territoryLocality": null,
                    "groupId": 7, "requestPending": false,
                    "holder": {"type": "overseer", "name": "${name}x", "since": null, "isYou": false}
                }]}""",
            )
        }
    }

    @Test
    fun `an emergency family name that fills its varchar(190) column parses`() {
        val name = "F".repeat(190)
        val overview = JsonCodec.emergencyOverview(
            """{"groups": [{"id": 7, "label": "Group 7"}], "families": [{
                "id": "family-1", "groupId": 7, "name": "$name", "memberCount": 3,
                "hasRecord": false, "recordUpdatedAt": null, "hasActiveInvite": false,
                "createdAt": "2030-01-01 00:00:00", "updatedAt": "2030-01-01 00:00:00"
            }]}""",
        )
        assertEquals(name, overview.families.single().name)
    }

    @Test
    fun `a report publisher with the longest possible display name parses`() {
        // first name (100) + space + last name (100): see Participants name limits.
        val name = "A".repeat(100) + " " + "B".repeat(100)
        val overview = JsonCodec.selfReportOverview(
            """{"periods": [{"month": 2, "year": 2030}, {"month": 3, "year": 2030}], "people": [{
                "participantId": "parent", "displayName": "$name", "isSelf": true, "pioneerStatus": "none",
                "isContinuousAuxiliary": false,
                "reports": [{"month": 2, "year": 2030, "report": null}, {"month": 3, "year": 2030, "report": null}]
            }]}""",
        )
        assertEquals(name, overview.people.single().displayName)
    }

    @Test
    fun `a service group label that fills its varchar(120) column parses`() {
        val label = "G".repeat(120)
        val listed = JsonCodec.territoryRequestList(
            """{"groups": [{"id": 7, "label": "$label"}], "requests": [], "cards": []}""",
        )
        assertEquals(label, listed.groups.single().label)
    }
}
