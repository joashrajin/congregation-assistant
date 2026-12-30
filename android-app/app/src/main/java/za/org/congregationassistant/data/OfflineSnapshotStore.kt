package za.org.congregationassistant.data

import android.app.KeyguardManager
import android.content.Context
import android.os.Build
import org.json.JSONObject
import java.io.File
import java.security.MessageDigest
import java.time.Duration
import java.time.Instant
import java.time.LocalDateTime
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.util.concurrent.atomic.AtomicLong

/**
 * Whether the saved-copy key can require an unlocked phone. Before Android 15
 * such a key needs a screen lock, which a participant's phone may not have;
 * a phone without one is never locked, so the rule would protect nothing
 * there and would only stop the copy being kept. (Saved maps belong to
 * administrator phones, which always have a lock, and keep the strict rule.)
 */
internal fun snapshotKeyRequiresUnlockedDevice(context: Context): Boolean =
    Build.VERSION.SDK_INT >= Build.VERSION_CODES.VANILLA_ICE_CREAM ||
        context.getSystemService(KeyguardManager::class.java)?.isDeviceSecure == true

/** One saved WordPress answer and when it was saved ("yyyy-MM-dd HH:mm:ss", UTC). */
internal data class OfflineSnapshot(val raw: String, val savedAt: String)

/**
 * The last schedule and Overview this phone loaded, kept so they open with a
 * weak or no connection. Each is the server's own answer, so it is read back
 * with the same checks as a fresh one. Beside them is the phone's participant
 * id from its last profile, so the saved schedule still marks the person's
 * own rows.
 *
 * Like the saved maps they are encrypted with a non-exportable Keystore key
 * that works only while the phone is unlocked (see
 * [snapshotKeyRequiresUnlockedDevice] for phones without a screen lock), live
 * in no-backup storage, and
 * belong to one paired connection: a different connection, a damaged file or
 * a copy older than [MAX_AGE] is erased.
 */
internal class OfflineSnapshotStore(
    private val directory: File,
    private val cipher: OfflineMapCipher,
    private val now: () -> Instant = Instant::now,
) {
    constructor(context: Context) : this(
        File(context.noBackupFilesDir, DIRECTORY_NAME),
        KeystoreOfflineMapCipher(alias = KEY_ALIAS) { snapshotKeyRequiresUnlockedDevice(context) },
    )

    enum class Kind(val fileName: String) {
        SCHEDULE("schedule.bin"),
        ASSIGNMENTS("assignments.bin"),

        /** The participant id from /me, not a whole answer: whose rows the saved schedule marks. */
        PARTICIPANT("participant.bin"),

        /** The notices that are showing, except those for the elders; their files stay online. */
        MESSAGES("messages.bin"),
    }

    private val lock = Any()
    private val eraseCount = AtomicLong(0)

    /**
     * Goes up each time the app erases the saved copies with [clear] or [markErased].
     * Callers note it before dispatching a background [save], so a copy that was still
     * being written when the connection ended is not put back. Safe to read on the main
     * thread: it never waits for [lock].
     */
    fun eraseCount(): Long = eraseCount.get()

    /**
     * Marks the saved copies as erased without waiting for [lock], so an in-flight
     * [save] aborts before writing stale data while [clear] runs on `Dispatchers.IO`.
     * Safe to call on the main thread.
     */
    fun markErased() {
        eraseCount.incrementAndGet()
    }

    /** What each file holds now and when it was saved, so an unchanged answer is not rewritten. */
    private val stored = mutableMapOf<Kind, Pair<String, Long>>()

    /**
     * Save [raw] for this connection. An answer identical to the one saved in
     * the last [REWRITE_UNCHANGED_AFTER] is skipped; after that it is saved
     * again so its time stays honest and it doesn't age out. True when it was
     * written; false (and nothing written) when [ifEraseCount] is given and the
     * store was erased since it was read. Throws when the phone can't store it;
     * callers ignore that.
     */
    fun save(
        deviceId: String,
        kind: Kind,
        answer: String,
        ifEraseCount: Long? = null,
    ): Boolean = synchronized(lock) {
        if (ifEraseCount != null && ifEraseCount != eraseCount.get()) return false
        val raw = if (kind == Kind.SCHEDULE) withoutStudentSlips(answer) else answer
        val digest = digest(deviceId, raw)
        val savedAt = now().epochSecond
        val previous = stored[kind]
        if (
            previous?.first == digest &&
            savedAt - previous.second in 0 until REWRITE_UNCHANGED_AFTER.seconds &&
            File(directory, kind.fileName).exists()
        ) {
            return false
        }
        val json = JSONObject()
            .put("version", 1)
            .put("device", deviceHash(deviceId))
            .put("savedAt", savedAt)
            .put("raw", raw)
        // The schedule was asked for with every classroom's slots.
        if (kind == Kind.SCHEDULE) json.put("classrooms", true)
        val encrypted = cipher.encrypt(json.toString().toByteArray(Charsets.UTF_8))
        if (ifEraseCount != null && ifEraseCount != eraseCount.get()) return false
        directory.mkdirs()
        stored.remove(kind)
        writeOfflineFileAtomically(File(directory, kind.fileName), encrypted)
        stored[kind] = digest to savedAt
        true
    }

    /** The saved copy for this connection, or null when there is none it may show. */
    fun load(deviceId: String, kind: Kind): OfflineSnapshot? = synchronized(lock) {
        val file = File(directory, kind.fileName)
        if (!file.exists()) return null
        val json = try {
            val decrypted = cipher.decrypt(file.readBytes())
            try {
                JSONObject(String(decrypted, Charsets.UTF_8))
            } finally {
                decrypted.fill(0)
            }
        } catch (error: Exception) {
            // A locked phone or a passing storage error leaves the copy for later.
            if (error.isPermanentOfflineDamage()) {
                if (
                    error is android.security.keystore.KeyPermanentlyInvalidatedException ||
                    error is java.security.UnrecoverableKeyException ||
                    error is OfflineMapKeyMissingException
                ) {
                    // The key sealed every saved copy, so all of them go with it,
                    // and the memory of what was saved, so the next answer is written.
                    erase()
                } else {
                    remove(kind)
                }
            }
            return null
        }
        val raw = json.opt("raw") as? String
        val savedAt = json.optLong("savedAt", -1)
        val age = Duration.between(Instant.ofEpochSecond(savedAt.coerceAtLeast(0)), now())
        if (
            raw == null ||
            json.optInt("version") != 1 ||
            json.optString("device") != deviceHash(deviceId) ||
            savedAt <= 0 ||
            age > MAX_AGE ||
            age.isNegative && age.abs() > CLOCK_SKEW ||
            // Saved by an app that knew only the main hall: the other rooms' empty slots are missing,
            // and each name there has its room beside it. With one classroom both answers are the same.
            kind == Kind.SCHEDULE && !json.optBoolean("classrooms") && usesOtherClassrooms(raw)
        ) {
            remove(kind)
            return null
        }
        stored[kind] = digest(deviceId, raw) to savedAt
        OfflineSnapshot(
            raw = raw,
            savedAt = LocalDateTime.ofEpochSecond(savedAt, 0, ZoneOffset.UTC).format(WORDPRESS_UTC),
        )
    }

    fun remove(kind: Kind) = synchronized(lock) {
        stored.remove(kind)
        File(directory, kind.fileName).delete()
    }

    /** Bytes the saved copies take on this phone. */
    fun sizeBytes(): Long = synchronized(lock) {
        directory.listFiles()?.sumOf { it.length() } ?: 0L
    }

    fun clear() = synchronized(lock) {
        eraseCount.incrementAndGet()
        erase()
    }

    /**
     * The erase itself. Self-repair on a permanently lost key calls this directly
     * so it does not invalidate an unrelated in-flight save for the same connection.
     */
    private fun erase() {
        stored.clear()
        directory.listFiles()?.forEach { it.delete() }
        directory.delete()
        runCatching { cipher.destroyKey() }.onFailure {}
    }

    /** Whether a saved schedule has more classrooms than the main hall, or still a name in one. */
    private fun usesOtherClassrooms(raw: String): Boolean = raw.contains("\"classroom\":\"aux_") ||
        runCatching { JSONObject(raw).optInt("classroomCount", 1) }.getOrDefault(1) > 1

    /** The S-89 slips are for sending while online, so they are never kept on the phone. */
    private fun withoutStudentSlips(raw: String): String {
        if (!raw.contains("\"studentSlips\"")) return raw
        val schedule = JSONObject(raw)
        val weeks = schedule.optJSONArray("weeks") ?: return raw
        for (index in 0 until weeks.length()) weeks.optJSONObject(index)?.remove("studentSlips")
        return schedule.toString()
    }

    private fun deviceHash(deviceId: String): String =
        MessageDigest.getInstance("SHA-256")
            .digest("offline-snapshot\u0000$deviceId".toByteArray())
            .joinToString("") { "%02x".format(it) }

    private fun digest(deviceId: String, raw: String): String =
        MessageDigest.getInstance("SHA-256")
            .digest("$deviceId\u0000$raw".toByteArray())
            .joinToString("") { "%02x".format(it) }

    internal companion object {
        const val DIRECTORY_NAME = "offline-snapshot"
        const val KEY_ALIAS = "offline-snapshot-v1"

        /** A schedule older than this is more misleading than helpful. */
        val MAX_AGE: Duration = Duration.ofDays(30)

        /** An unchanged answer is written again only this often (the app refreshes every few minutes). */
        val REWRITE_UNCHANGED_AFTER: Duration = Duration.ofHours(1)

        /** A copy "saved in the future" beyond this means the clock was wrong; don't trust it. */
        private val CLOCK_SKEW: Duration = Duration.ofDays(1)

        private val WORDPRESS_UTC: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss")
    }
}
