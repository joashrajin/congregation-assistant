package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The privacy policy the app opens, and what Settings says a lock screen shows. */
class PrivacyPolicyLinkTest {
    @Test
    fun theAppOpensThePolicyNamedOnGooglePlay() {
        val listing = Files.readString(findRepositoryFile("android-app/store-listing/listing.md"))
        val onPlay = Regex("""^\| Privacy policy \| (\S+) \|$""", RegexOption.MULTILINE).findAll(listing).toList()

        assertEquals(1, onPlay.size)
        assertEquals(onPlay.single().groupValues[1], PRIVACY_POLICY_URL)
        assertTrue(PRIVACY_POLICY_URL.startsWith("https://"))
    }

    @Test
    fun settingsDoesNotPromiseWhatTheLockScreenHides() {
        // A notice is private on a secure lock screen only while Android hides sensitive content.
        assertFalse(MESSAGE_NOTIFICATION_INFO.contains("lock screen says only"))
        assertTrue(MESSAGE_NOTIFICATION_INFO.contains("can show a notice's title and text on its lock screen"))
        // Reminders and inbox updates are secret, which a secure lock hides. What a phone without
        // one does depends on its Android version, so the texts promise nothing there.
        listOf(reminderInfo(checksAfterUnlock = false), INBOX_NOTIFICATION_INFO).forEach { info ->
            assertTrue(info, info.contains("locked phone with a PIN, pattern or password hides them"))
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find repository file: $relativePath")
    }
}
