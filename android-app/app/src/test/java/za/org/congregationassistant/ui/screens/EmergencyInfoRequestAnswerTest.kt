package za.org.congregationassistant.ui.screens

import java.io.File
import java.io.IOException
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.EmergencyAddress
import za.org.congregationassistant.data.EmergencyInfoRequest
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.SelfEmergencyInfo
import za.org.congregationassistant.ui.SELF_EMERGENCY_CHANGED_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_CONFIRMED_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_TRY_AGAIN_MESSAGE
import za.org.congregationassistant.ui.SelfEmergencyChange
import za.org.congregationassistant.ui.SelfEmergencyUiState
import za.org.congregationassistant.ui.afterConfirm
import za.org.congregationassistant.ui.changeSelfEmergency
import za.org.congregationassistant.ui.profileAfterEmergencyAnswer
import za.org.congregationassistant.ui.refusal
import za.org.congregationassistant.ui.saysTheSameAs

/** The congregation's request for a family's emergency info: its card on the Overview, and what answers it. */
class EmergencyInfoRequestAnswerTest {
    private val sources = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant")

    @Test
    fun `Still up to date needs a record, and the next save sends the version it gave`() {
        val info = SelfEmergencyInfo(
            familyId = "f-1",
            hasFamily = true,
            canEdit = true,
            hasRecord = true,
            payload = PublisherEmergencyPayload(contactName = "Alex Example"),
            updatedAt = "2029-06-30 10:00:00",
        )
        assertTrue(selfEmergencyCanConfirm(info))
        assertFalse(selfEmergencyCanConfirm(null))
        assertFalse(selfEmergencyCanConfirm(info.copy(hasRecord = false, updatedAt = null)))
        assertFalse(selfEmergencyCanConfirm(info.copy(canEdit = false)))
        assertFalse(selfEmergencyCanConfirm(info.copy(updatedAt = null)))

        val sent = SelfEmergencyUiState(info = info, loading = false, saving = true, overOverview = true)
        val confirmed = sent.afterConfirm(version = "2030-01-07 09:12:44", refusal = null)
        assertEquals("2030-01-07 09:12:44", confirmed.info?.updatedAt)
        assertEquals(info.payload, confirmed.info?.payload)
        assertEquals(SELF_EMERGENCY_CONFIRMED_MESSAGE, confirmed.message)
        assertTrue(confirmed.canEdit)
        assertTrue(confirmed.overOverview)
        // Refused: the record as shown, no thanks, and why.
        val refused = sent.afterConfirm(version = null, refusal = "Somebody else changed this.")
        assertEquals(info, refused.info)
        assertNull(refused.message)
        assertEquals("Somebody else changed this.", refused.saveError)
        assertFalse(refused.saving)
    }

    @Test
    fun `every filled-in detail shows by its label, as Still up to date is said of all of them`() {
        val full = PublisherEmergencyPayload(
            contactName = "Alex Example",
            contactPhone = "000 000 0001",
            contactEmail = "alex@example.org",
            currentAddress = EmergencyAddress("1 Sample Street", "Block C", "Flat 2", "Northville", "Riverton", "East", "0001", "Exampleland", -1.0, 2.0),
            emergencyContactName = "Bea Example",
            emergencyContactRelationship = "Sister",
            emergencyContactPhone = "000 000 0002",
            emergencyContactEmail = "bea@example.org",
            emergencyAddress = EmergencyAddress(line1 = "5 Test Road", suburb = "Southville", city = "Riverton", postalCode = "0002"),
            additionalNotes = "Alex is allergic to nuts.\nThe key is with Bea.",
        )
        assertEquals(
            listOf(
                "Contact name" to "Alex Example",
                "Contact phone" to "000 000 0001",
                "Contact email" to "alex@example.org",
                "Current address" to "Flat 2, 1 Sample Street, Block C, Northville, Riverton, East, 0001, Exampleland",
                "Emergency contact name" to "Bea Example",
                "Relationship" to "Sister",
                "Emergency contact phone" to "000 000 0002",
                "Emergency contact email" to "bea@example.org",
                "Emergency contact address" to "5 Test Road, Southville, Riverton, 0002",
                "Additional notes" to "Alex is allergic to nuts.\nThe key is with Bea.",
            ),
            selfEmergencyDetails(full),
        )
        // A number without a name shows, and a field left empty does not.
        assertEquals(
            listOf("Contact phone" to "000 000 0001", "Additional notes" to "Ring the bell twice."),
            selfEmergencyDetails(
                PublisherEmergencyPayload(
                    contactName = " ",
                    contactPhone = "000 000 0001",
                    currentAddress = EmergencyAddress(),
                    additionalNotes = "Ring the bell twice.",
                ),
            ),
        )
    }

    /** WordPress as a save meets it: it refuses a version that is not the record's own. */
    private class Family(var record: SelfEmergencyInfo) {
        val sent = mutableListOf<String?>()
        var reads = 0
        var reachable = true

        /** What another member of the family does as a save arrives. */
        var meanwhile: (Family.() -> Unit)? = null

        fun moves(payload: PublisherEmergencyPayload? = record.payload) {
            record = record.copy(payload = payload, updatedAt = "2030-01-07 09:00:0${sent.size + reads + 1}")
        }

        fun send(version: String?, payload: PublisherEmergencyPayload): Result<SelfEmergencyInfo> {
            sent += version
            meanwhile?.invoke(this)
            if (version != record.updatedAt) {
                return Result.failure(ApiException(409, "clm_stale_row", "Someone else changed this. Refresh and try again."))
            }
            moves(payload)
            return Result.success(record)
        }

        fun read(): Result<SelfEmergencyInfo> {
            reads += 1
            return if (reachable) Result.success(record) else Result.failure(IOException("down"))
        }
    }

    private val shownRecord = SelfEmergencyInfo(
        familyId = "f-1",
        familyName = "Example family",
        hasFamily = true,
        canEdit = true,
        hasRecord = true,
        payload = PublisherEmergencyPayload(contactName = "Alex Example", contactPhone = "000 000 0001"),
        updatedAt = "2029-06-30 10:00:00",
    )
    private val typed = PublisherEmergencyPayload(contactName = "Alex Example", contactPhone = "000 000 0009")

    private fun Family.save(
        stillOpen: Boolean = true,
        payload: PublisherEmergencyPayload = typed,
        sent: List<PublisherEmergencyPayload> = listOf(payload),
    ): SelfEmergencyChange<SelfEmergencyInfo> = runBlocking {
        changeSelfEmergency(shownRecord, send = { send(it, payload) }, read = { read() }, stillOpen = { stillOpen }, sent = sent)
    }

    private fun SelfEmergencyChange<*>.told(): String? =
        refusal(shownRecord, SELF_EMERGENCY_CHANGED_MESSAGE) { (it as? ApiException)?.message ?: "Could not reach the server." }

    @Test
    fun `a correction is saved after somebody in the family only tapped Still up to date`() {
        // Also when it was the person's own tap, whose answer was lost on the way.
        val family = Family(shownRecord).apply { moves() }
        val confirmedVersion = family.record.updatedAt
        val change = family.save()
        assertEquals(typed, change.result.getOrThrow().payload)
        assertEquals(typed, family.record.payload)
        assertEquals(listOf(shownRecord.updatedAt, confirmedVersion), family.sent)
        assertNull(change.told())
        // What was read in between is older than what was saved.
        assertNull(change.reread)

        // Nothing in the way: sent once, and nothing is read.
        val quiet = Family(shownRecord)
        assertTrue(quiet.save().result.isSuccess)
        assertEquals(1, quiet.sent.size)
        assertEquals(0, quiet.reads)
    }

    @Test
    fun `it goes again by itself only once, and never over changed details or for a closed record`() {
        // Somebody really changed the record: the form starts again from it, and says so.
        val changed = Family(shownRecord).apply { moves(typed.copy(contactPhone = "000 000 0005")) }
        val refused = changed.save()
        assertTrue(refused.result.isFailure)
        assertEquals(1, changed.sent.size)
        assertEquals("000 000 0005", changed.record.payload?.contactPhone)
        assertEquals(changed.record, refused.reread?.getOrNull())
        assertEquals(SELF_EMERGENCY_CHANGED_MESSAGE, refused.told())

        // Confirmed again and again: the second try is the last, and nobody is told of a change.
        val busy = Family(shownRecord).apply { meanwhile = { moves() } }
        val twice = busy.save()
        assertEquals(2, busy.sent.size)
        assertEquals(SELF_EMERGENCY_TRY_AGAIN_MESSAGE, twice.told())

        // Not read again, so nobody knows what changed: the form is as it was.
        val offline = Family(shownRecord).apply { moves(); reachable = false }
        val unread = offline.save()
        assertEquals(1, offline.sent.size)
        assertEquals(SELF_EMERGENCY_TRY_AGAIN_MESSAGE, unread.told())

        // The person has left, or another connection is open: nothing more is sent.
        val left = Family(shownRecord).apply { moves() }
        left.save(stillOpen = false)
        assertEquals(1, left.sent.size)
    }

    @Test
    fun `an earlier save whose answer was lost is no change by somebody else`() {
        // The same once more: WordPress has it already, with the email address in small letters.
        val capital = typed.copy(contactEmail = "Alex@Example.org")
        val arrived = Family(shownRecord).apply { moves(typed.copy(contactEmail = "alex@example.org")) }
        assertTrue(arrived.save(payload = capital).result.isSuccess)
        assertEquals(2, arrived.sent.size)

        // One more thing typed after it: that is saved too, over what this phone sent itself.
        val more = typed.copy(additionalNotes = "Ring the bell twice.")
        val corrected = Family(shownRecord).apply { moves(typed) }
        val change = corrected.save(payload = more, sent = listOf(typed, more))
        assertNull(change.told())
        assertEquals(more, corrected.record.payload)

        // Refused again: the form keeps the record it started from, and so what was typed.
        val busy = Family(shownRecord).apply { moves(typed); meanwhile = { moves() } }
        val twice = busy.save(payload = more, sent = listOf(typed, more))
        assertEquals(2, busy.sent.size)
        assertNull(twice.reread)
        assertEquals(SELF_EMERGENCY_TRY_AGAIN_MESSAGE, twice.told())

        // Somebody else changed it after that save: theirs is not saved over.
        val changed = Family(shownRecord).apply { moves(typed.copy(contactPhone = "000 000 0005")) }
        assertEquals(SELF_EMERGENCY_CHANGED_MESSAGE, changed.save(payload = more, sent = listOf(typed, more)).told())
        assertEquals(1, changed.sent.size)
    }

    @Test
    fun `any other refusal keeps the words of WordPress`() {
        fun refuse(failure: Exception): Pair<SelfEmergencyChange<String>, Int> {
            var reads = 0
            val change = runBlocking {
                changeSelfEmergency<String>(
                    shownRecord,
                    send = { Result.failure(failure) },
                    read = { reads += 1; Result.success(shownRecord) },
                    stillOpen = { true },
                )
            }
            return change to reads
        }
        // The right to change it is gone, so what holds now is read, but nothing is sent again.
        val (notPrimary, read) = refuse(ApiException(403, "emergency_not_primary", "Only your family's primary contact can change this."))
        assertEquals("Only your family's primary contact can change this.", notPrimary.told())
        assertEquals(1, read)
        assertEquals(shownRecord, notPrimary.reread?.getOrNull())
        val (offline, none) = refuse(IOException("down"))
        assertEquals("Could not reach the server.", offline.told())
        assertEquals(0, none)
    }

    @Test
    fun `the form starts again only over other details, not over a new version of the same ones`() {
        assertTrue(shownRecord.copy(updatedAt = "2030-01-07 09:12:44").saysTheSameAs(shownRecord))
        assertFalse(shownRecord.copy(payload = typed).saysTheSameAs(shownRecord))
        assertFalse(shownRecord.copy(hasRecord = false, payload = null, updatedAt = null).saysTheSameAs(shownRecord))
        assertFalse(shownRecord.copy(familyId = "f-2").saysTheSameAs(shownRecord))
        // The form's fields go by the same two (SavedStateKeyTest, DialogSavedStateTest).
        val same = File(sources, "ui/AppViewModel.kt").readText().substringAfter("fun SelfEmergencyInfo.saysTheSameAs(").substringBefore("\n\n")
        assertTrue(same.contains("familyId == other.familyId && payload == other.payload"))

        val viewModel = File(sources, "ui/AppViewModel.kt").readText()
        listOf("fun submitSelfEmergencyInfo(", "fun confirmSelfEmergencyInfo() {").forEach { start ->
            val body = viewModel.substringAfter(start).substringBefore("\n    }\n")
            assertTrue(start, body.contains("changeSelfEmergency(\n                shown = info,"))
            assertTrue(start, body.contains("stillOpen = { generation == selfEmergencyGeneration },"))
            // The answer shows first: reading the Inbox again after it can end the screens of a phone without a lock.
            assertTrue(start, body.indexOf("state.withSavedHouseholdEmergency(") in 0 until body.indexOf("emergencyInfoAnswered()"))
        }
        // Each save is remembered while its form is open, as its answer can be lost. A form opened
        // again starts from the record as read, without what was sent.
        val save = viewModel.substringAfter("fun submitSelfEmergencyInfo(").substringBefore("\n    }\n")
        assertTrue(save.contains("val sent = current.sent + payload\n") && save.contains("message = null, sent = sent)"))
        assertTrue(save.contains("                sent = sent,\n"))
        assertTrue(viewModel.substringAfter("fun dismissSelfEmergencyMessage() {").substringBefore("\n    }\n").contains("sent = emptyList()"))
    }

    @Test
    fun `the request goes from the Overview at once, and an older answer does not bring it back`() {
        val asked = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.PARTICIPANT,
            scopes = listOf("assignments:self"),
            participant = ParticipantIdentity("p-1", "Alex Example"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
            emergencyInfoRequest = EmergencyInfoRequest(2, "Please look at it.", "2030-01-07 08:00:00", "f-1", "Example family", true),
        )
        assertEquals(asked, profileAfterEmergencyAnswer(asked, answeredSince = false))
        assertNull(profileAfterEmergencyAnswer(asked, answeredSince = true)?.emergencyInfoRequest)
        assertNull(profileAfterEmergencyAnswer(null, answeredSince = true))

        val viewModel = File(sources, "ui/AppViewModel.kt").readText()
        fun body(start: String) = viewModel.substringAfter(start).substringBefore("\n    }\n")
        assertTrue(body("private fun emergencyInfoAnswered() {").contains("profile = state.profile?.copy(emergencyInfoRequest = null)"))
        // Both answers end it: a save, and "Still up to date".
        assertTrue(body("fun submitSelfEmergencyInfo(").contains("if (failure == null) emergencyInfoAnswered()"))
        assertTrue(body("fun confirmSelfEmergencyInfo() {").contains("if (confirmed.isSuccess) emergencyInfoAnswered()"))
        assertTrue(body("fun confirmSelfEmergencyInfo() {").contains("latest.afterConfirm(confirmed.getOrNull(), refusal)"))
        // A load that asked GET /me before that, on either kind of phone, goes by it.
        assertEquals(2, viewModel.split("answeredSince = emergencyInfoAnswers != emergencyAnswersBefore,").size - 1)
    }

    @Test
    fun `the card asks to review what there is, or to enter it`() {
        val asked = EmergencyInfoRequest(1, "Please look at it.", "", "f-1", "Example family", hasRecord = true)
        assertEquals("Review family emergency info", emergencyRequestTitle(asked))
        assertEquals("Review emergency info", emergencyRequestButton(asked))
        assertEquals("Enter family emergency info", emergencyRequestTitle(asked.copy(hasRecord = false)))
        assertEquals("Enter emergency info", emergencyRequestButton(asked.copy(hasRecord = false)))
    }

    @Test
    fun `nothing a person can read says household`() {
        val literal = Regex("\"((?:[^\"\\\\]|\\\\.)*)\"")
        val code = Regex("\\$\\{[^}]*\\}|\\$\\w+")
        val found = File(sources, "ui")
            .walkTopDown().filter { it.extension == "kt" }
            .flatMap { file ->
                file.readLines().filterNot { it.trimStart().startsWith("//") || it.trimStart().startsWith("*") || it.trimStart().startsWith("/*") }
                    .flatMap { line -> literal.findAll(line).map { it.groupValues[1].replace(code, "") } }
                    .filter { it.contains("household", ignoreCase = true) }
                    // Keys, tags and WordPress's own codes stay as they are.
                    .filterNot { Regex("[a-z_-]+").matches(it) }
                    .map { "${file.name}: $it" }
            }.toList()
        assertEquals(emptyList<String>(), found)
    }
}
