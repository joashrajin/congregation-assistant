package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException

/**
 * What the phone does when WordPress refuses an offer or a talk's groups, with the errors of
 * contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json.
 */
class PublicTalkHospitalityFailureTest {
    private val errors = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json")))
        .getJSONObject("errors")

    private fun refusal(name: String, message: String = "Refused."): ApiException {
        val error = errors.getJSONObject(name)
        return ApiException(error.getInt("status"), error.getString("code"), message)
    }

    @Test
    fun `WordPress's reason is shown, not a pairing or try-again message`() {
        val notInTheGroups = errors.getJSONObject("notInTheGroups")
        for (key in listOf("message", "twoGroupsMessage", "threeGroupsMessage")) {
            val message = notInTheGroups.getString(key)
            assertEquals(key, message, refusal("notInTheGroups", message).userMessage)
        }
        val inactive = "A group chosen for hospitality is no longer active. Refresh and choose again."
        assertEquals(inactive, refusal("inactiveGroup", inactive).userMessage)
    }

    @Test
    fun `a refused offer reloads when someone offered first or the groups changed`() {
        assertTrue(reloadsAfterHospitalityFailure(refusal("notInTheGroups")))
        assertTrue(reloadsAfterHospitalityFailure(ApiException(409, "clm_hospitality_arranged", "Someone has already offered hospitality for this speaker.")))
        // Any other 403 is about this phone, not the talk.
        assertFalse(reloadsAfterHospitalityFailure(ApiException(403, "clm_participant_required", "Link this device to a publisher first.")))
        assertFalse(reloadsAfterHospitalityFailure(IOException("No connection")))
        assertFalse(reloadsAfterHospitalityFailure(null))
    }

    @Test
    fun `a publisher who is away that day reads why, and the talk is loaded again`() {
        val error = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-public-talk-hospitality-v1.json")))
            .getJSONObject("errors").getJSONObject("notAvailable")
        for (key in listOf("message", "hostMessage")) {
            val refused = ApiException(error.getInt("status"), error.getString("code"), error.getString(key))
            assertEquals(key, error.getString(key), refused.userMessage)
            assertTrue(reloadsAfterHospitalityFailure(refused))
        }
    }

    @Test
    fun `an offer or withdrawal that was saved loads the person's own assignments again and keeps the thanks`() {
        assertTrue(reloadsAfterHospitality(null))
        assertTrue(reloadsAfterHospitality(refusal("notInTheGroups")))
        assertFalse(reloadsAfterHospitality(IOException("No connection")))

        val source = Files.readString(Path.of(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val saving = source.substringAfter("fun setPublicTalkHospitality(").substringBefore("\n    }\n")
        val reload = saving.substringAfter("if (reloadsAfterHospitality(")
        assertTrue(reload.contains("loadConnectedData(keepNotice = true, keepError = true, scheduleOnly = true)"))
    }

    @Test
    fun `a talk saved with a group no longer active loads the groups again`() {
        assertTrue(reloadsAfterPublicTalkSaveFailure(refusal("inactiveGroup")))
        // Somebody else planned a talk for that date after this phone read the schedule.
        assertTrue(reloadsAfterPublicTalkSaveFailure(ApiException(409, "clm_talk_date_taken", "This date already has a public talk. Edit that talk instead.")))
        assertFalse(
            reloadsAfterPublicTalkSaveFailure(
                ApiException(409, "clm_version_conflict", "This public talk changed after you opened it. Refresh and try again."),
            ),
        )
        assertFalse(reloadsAfterPublicTalkSaveFailure(ApiException(400, "clm_speaker_name_required", "Enter the visiting speaker's name.")))
        assertFalse(reloadsAfterPublicTalkSaveFailure(null))
    }

    @Test
    fun `a date that is taken meanwhile closes the dialog of a visit, and Add public talk stays open`() {
        val taken = ApiException(409, "clm_talk_date_taken", "This date already has a public talk.")
        assertTrue(dismissesPublicTalkCreatorOnFailure(taken, forVisit = true))
        assertFalse(dismissesPublicTalkCreatorOnFailure(taken, forVisit = false))
        assertFalse(dismissesPublicTalkCreatorOnFailure(ApiException(409, "clm_version_conflict", "Changed."), forVisit = true))
        assertFalse(dismissesPublicTalkCreatorOnFailure(ApiException(400, "clm_invalid_hospitality_groups", "Retired."), forVisit = true))
        assertFalse(dismissesPublicTalkCreatorOnFailure(null, forVisit = true))

        val source = Files.readString(Path.of(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val create = source.substringAfter("fun createPublicTalk(").substringBefore("\n    }\n")
        val conflictBranch = create.substringAfter("if (dismissesPublicTalkCreatorOnFailure(").substringBefore("return@launch")
        assertTrue(conflictBranch.contains("addingPublicTalk = false"))
        assertTrue(conflictBranch.contains("visitPeopleStart = null"))
        assertTrue(conflictBranch.contains("publicTalkPeople = null"))
        assertTrue(conflictBranch.contains("notice = failure?.let(::readable)"))
        assertTrue(conflictBranch.contains("loadConnectedData(keepNotice = true, scheduleOnly = true)"))
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}
