package za.org.congregationassistant.data

import android.content.Context
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyPermanentlyInvalidatedException
import android.security.keystore.KeyProperties
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.security.KeyStore
import java.security.MessageDigest
import java.security.UnrecoverableKeyException
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import javax.crypto.AEADBadTagException
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

/** One territory card saved on this phone for offline use. */
data class OfflineTerritoryCard(
    val detail: TerritoryCardDetail,
    /** WordPress-style UTC time the copy was saved, "yyyy-MM-dd HH:mm:ss". */
    val savedAt: String,
)

/** The saved maps could not be written on this phone (storage or Keystore), not a network problem. */
internal class OfflineMapStorageException(cause: Throwable) :
    Exception("The maps could not be saved on this phone.", cause)

/** The key behind the saved maps is gone, so they can never be read again. */
internal class OfflineMapKeyMissingException : IOException("The offline-map key is missing")

/** Encrypts saved maps at rest; the device implementation uses Android Keystore. */
internal interface OfflineMapCipher {
    fun encrypt(plain: ByteArray): ByteArray

    fun decrypt(sealed: ByteArray): ByteArray

    fun destroyKey()
}

/**
 * AES-256-GCM with a non-exportable Keystore key that works only while the
 * phone is unlocked, when [requireUnlockedDevice] says so. A key keeps the
 * rule it was made with, so each rule has its own alias: when the answer
 * changes (a screen lock added or removed), the old key is no longer found,
 * what it sealed reads as damage and is erased, and a key with the right rule
 * is made. Each file is [12-byte IV][ciphertext + tag].
 */
internal class KeystoreOfflineMapCipher(
    private val alias: String = ALIAS,
    private val requireUnlockedDevice: () -> Boolean = { true },
) : OfflineMapCipher {
    private var cachedKeyStore: KeyStore? = null

    private fun keyStore(): KeyStore =
        cachedKeyStore ?: KeyStore.getInstance(KEYSTORE).apply { load(null) }.also {
            cachedKeyStore = it
        }

    @Synchronized
    override fun encrypt(plain: ByteArray): ByteArray {
        val cipher = Cipher.getInstance(TRANSFORMATION)
        val aliasName = currentAlias()
        try {
            cipher.init(Cipher.ENCRYPT_MODE, key(aliasName))
        } catch (error: Exception) {
            if (error is KeyPermanentlyInvalidatedException || error is UnrecoverableKeyException) {
                destroyKey()
                cipher.init(Cipher.ENCRYPT_MODE, generateKey(aliasName))
            } else {
                throw error
            }
        }
        val iv = cipher.iv
        require(iv.size == IV_BYTES) { "Unexpected offline-map IV size" }
        return iv + cipher.doFinal(plain)
    }

    @Synchronized
    override fun decrypt(sealed: ByteArray): ByteArray {
        require(sealed.size > IV_BYTES) { "Truncated offline map" }
        val existing = keyStore().getKey(currentAlias(), null) as? SecretKey
            ?: throw OfflineMapKeyMissingException()
        val cipher = Cipher.getInstance(TRANSFORMATION)
        cipher.init(
            Cipher.DECRYPT_MODE,
            existing,
            GCMParameterSpec(TAG_BITS, sealed, 0, IV_BYTES),
        )
        return cipher.doFinal(sealed, IV_BYTES, sealed.size - IV_BYTES)
    }

    @Synchronized
    override fun destroyKey() {
        val store = keyStore()
        listOf(alias, alias + WITHOUT_LOCK_SUFFIX).forEach { name ->
            if (store.containsAlias(name)) store.deleteEntry(name)
        }
    }

    private fun currentAlias(): String = if (requireUnlockedDevice()) alias else alias + WITHOUT_LOCK_SUFFIX

    private fun key(name: String): SecretKey =
        try {
            keyStore().getKey(name, null) as? SecretKey
        } catch (error: UnrecoverableKeyException) {
            null
        } ?: generateKey(name)

    private fun generateKey(name: String): SecretKey {
        // The key with the other rule sealed nothing this key can read; drop it.
        val other = if (name == alias) alias + WITHOUT_LOCK_SUFFIX else alias
        val store = keyStore()
        if (store.containsAlias(other)) store.deleteEntry(other)
        return KeyGenerator
            .getInstance(KeyProperties.KEY_ALGORITHM_AES, KEYSTORE)
            .apply {
                init(
                    KeyGenParameterSpec.Builder(
                        name,
                        KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT,
                    )
                        .setKeySize(256)
                        .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                        .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                        .setRandomizedEncryptionRequired(true)
                        .setUnlockedDeviceRequired(name == alias)
                        .build(),
                )
            }
            .generateKey()
    }

    private companion object {
        const val KEYSTORE = "AndroidKeyStore"
        const val ALIAS = "offline-territory-maps-v1"
        const val WITHOUT_LOCK_SUFFIX = "-without-lock"
        const val TRANSFORMATION = "AES/GCM/NoPadding"
        const val IV_BYTES = 12
        const val TAG_BITS = 128
    }
}

/**
 * Only proof that saved data can never be read again counts as damage, which
 * erases it; a locked phone or a passing storage error does not. Shared by the
 * saved maps and the saved schedule copy so they erase on the same rule.
 */
internal fun Throwable.isPermanentOfflineDamage(): Boolean =
    this !is CredentialDeviceLockedException &&
        !isCredentialDeviceLockedFailure() &&
        (
            this is AEADBadTagException ||
                this is JSONException ||
                this is IllegalArgumentException ||
                this is OfflineMapKeyMissingException ||
                this is KeyPermanentlyInvalidatedException ||
                this is UnrecoverableKeyException
            )

/** Write [bytes] to a temporary file, sync to disk, then rename it over [target]. */
internal fun writeOfflineFileAtomically(target: File, bytes: ByteArray) {
    val temp = File(target.parentFile, target.name + ".tmp")
    try {
        temp.outputStream().use { out ->
            out.write(bytes)
            out.flush()
            try {
                out.fd.sync()
            } catch (_: Throwable) {
                // Some filesystems do not support fsync on this descriptor.
            }
        }
        if (!temp.renameTo(target)) {
            throw IOException("The offline copy could not be saved")
        }
    } catch (error: Throwable) {
        temp.delete()
        throw error
    }
}

/**
 * Optional offline copies of territory cards: the card details and its S-12
 * JPEG, encrypted, in no-backup app storage. Copies belong to one paired
 * phone connection; a different connection (or none) erases them.
 */
internal class OfflineTerritoryMapStore(
    private val directory: File,
    private val cipher: OfflineMapCipher,
) {
    constructor(context: Context) : this(
        File(context.noBackupFilesDir, DIRECTORY_NAME),
        KeystoreOfflineMapCipher(),
    )

    private val lock = Any()
    private val eraseCount = AtomicLong(0)

    /**
     * Goes up each time the app erases the saved maps with [clear] or [markErased]. A batch of
     * saves notes it at the start and passes it to [save] and [updateDetail],
     * so a map that was still downloading when the maps were erased is not put
     * back. Safe to read on the main thread: it never waits for a save.
     */
    fun eraseCount(): Long = eraseCount.get()

    /**
     * Marks the saved maps as erased without waiting for [lock], so a batch
     * still downloading stops before writing back cards while [clear] runs on
     * `Dispatchers.IO`. Safe to call on the main thread.
     */
    fun markErased() {
        eraseCount.incrementAndGet()
    }

    private val retainCount = AtomicLong(0)

    /** The cards the phone's list held at the latest [retainOnly]; read and written under [lock]. */
    private var retained: Set<String> = emptySet()

    /**
     * Goes up each time [retainOnly] is told which cards are still in the
     * phone's list. A batch of saves notes it when it reads that list and
     * passes it to [save] and [updateDetail], so a card that left the list
     * while its map was still downloading is not saved after all. Safe to read
     * on the main thread: it never waits for a save.
     */
    fun retainCount(): Long = retainCount.get()

    /** Whether a batch that began at [sinceRetainCount] has since been told this card left the list. */
    private fun leftTheListSince(sinceRetainCount: Long?, territoryId: String): Boolean =
        sinceRetainCount != null && sinceRetainCount != retainCount.get() && territoryId !in retained

    /**
     * Whether no saved card index exists on disk. Acquires [lock] and performs
     * disk I/O, so callers must invoke it on `Dispatchers.IO`.
     */
    fun isEmpty(): Boolean = synchronized(lock) { !File(directory, INDEX_FILE).exists() }

    fun cards(deviceId: String): List<OfflineTerritoryCard> = synchronized(lock) {
        index(deviceId)?.cards.orEmpty().sortedBy { it.detail.number }
    }

    fun savedRevision(deviceId: String, territoryId: String): String? = synchronized(lock) {
        index(deviceId)?.cards?.firstOrNull { it.detail.territoryId == territoryId }
            ?.detail?.mapCard?.revision
    }

    /** The saved card and its JPEG, or null when there is no readable copy. */
    fun load(deviceId: String, territoryId: String): Pair<OfflineTerritoryCard, ByteArray>? =
        synchronized(lock) {
            val card = index(deviceId)?.cards?.firstOrNull { it.detail.territoryId == territoryId }
                ?: return null
            val file = imageFile(territoryId)
            val image = try {
                cipher.decrypt(file.readBytes())
            } catch (error: Exception) {
                if (error.isOfflineMapDamage()) file.delete()
                return null
            }
            if (image.size != card.detail.mapCard?.byteSize) {
                file.delete()
                return null
            }
            card to image
        }

    /**
     * Throws [CredentialDeviceLockedException] while the phone is locked and
     * [OfflineMapStorageException] when the phone can't store the map.
     *
     * The map and its place in the list are written together under one lock,
     * so each saved card is complete on its own: stopping the app between two
     * cards of a batch loses nothing. False (and nothing written) when
     * [ifEraseCount] is given and the maps were erased since it was read, or
     * when [ifRetainCount] is given and the card has left the phone's list
     * since it was read.
     */
    fun save(
        deviceId: String,
        detail: TerritoryCardDetail,
        image: ByteArray,
        savedAt: String,
        ifEraseCount: Long? = null,
        ifRetainCount: Long? = null,
    ): Boolean {
        val reference = requireNotNull(detail.mapCard) { "Only cards with a map can be saved" }
        require(image.size == reference.byteSize) { "The map does not match its card" }
        return synchronized(lock) {
            if (ifEraseCount != null && ifEraseCount != eraseCount.get()) return@synchronized false
            if (leftTheListSince(ifRetainCount, detail.territoryId)) return@synchronized false
            storing {
                // Read the index first, so a copy from another connection is
                // erased before this card is written rather than after, and an
                // index that can't be read right now is never overwritten.
                val others = readIndex(deviceId)?.cards.orEmpty()
                    .filterNot { it.detail.territoryId == detail.territoryId }
                directory.mkdirs()
                writeAtomically(imageFile(detail.territoryId), cipher.encrypt(image))
                writeIndex(deviceId, others + OfflineTerritoryCard(detail, savedAt))
            }
            true
        }
    }

    /** Refresh a saved card's details when its map has not changed. */
    fun updateDetail(
        deviceId: String,
        detail: TerritoryCardDetail,
        savedAt: String,
        ifEraseCount: Long? = null,
        ifRetainCount: Long? = null,
    ): Boolean =
        synchronized(lock) {
            if (ifEraseCount != null && ifEraseCount != eraseCount.get()) return false
            if (leftTheListSince(ifRetainCount, detail.territoryId)) return false
            val current = index(deviceId) ?: return false
            val saved = current.cards.firstOrNull { it.detail.territoryId == detail.territoryId }
                ?: return false
            if (saved.detail.mapCard?.revision != detail.mapCard?.revision) return false
            if (!imageFile(detail.territoryId).isFile) return false
            storing {
                writeIndex(
                    deviceId,
                    current.cards.map {
                        if (it === saved) OfflineTerritoryCard(detail, savedAt) else it
                    },
                )
            }
            true
        }

    /**
     * Keep only these cards (the rest are no longer in the phone's list). A map
     * file that no listed card owns is deleted too: nothing could show it, and
     * the card it came from may no longer be this phone's to see. A batch that
     * is saving meanwhile is held to the same list (see [retainCount]), also
     * when the saved list can't be read just now.
     */
    fun retainOnly(deviceId: String, territoryIds: Set<String>) = synchronized(lock) {
        retained = territoryIds.toSet()
        retainCount.incrementAndGet()
        val current = try {
            readIndex(deviceId)
        } catch (_: IndexUnavailable) {
            // Unreadable just now (a locked phone): leave everything as it is.
            return@synchronized
        }
        val kept = current?.cards.orEmpty().filter { it.detail.territoryId in territoryIds }
        val keptFiles = kept.mapTo(mutableSetOf()) { imageFile(it.detail.territoryId).name }
        directory.listFiles()
            ?.filter { it.name.startsWith(IMAGE_FILE_PREFIX) && it.name !in keptFiles }
            ?.forEach { it.delete() }
        if (current == null || kept.size == current.cards.size) return@synchronized
        storing {
            writeIndex(deviceId, kept)
        }
    }

    /**
     * With no list, nothing here can be shown: remove what is left when the
     * app was stopped between writing the first card's map and its list.
     * Does nothing when there is a list, readable or not.
     */
    fun eraseIfUnlisted() = synchronized(lock) {
        if (File(directory, INDEX_FILE).exists() || !directory.exists()) return@synchronized
        erase()
    }

    /** Bytes the saved maps take on this phone. */
    fun sizeBytes(): Long = synchronized(lock) {
        directory.listFiles()?.sumOf { it.length() } ?: 0L
    }

    fun clear() = synchronized(lock) {
        eraseCount.incrementAndGet()
        erase()
    }

    /**
     * The erase itself. The store's own repairs (a copy from another
     * connection, a damaged list, an emptied list) call this directly, so
     * they don't stop a batch that is saving.
     */
    private fun erase() {
        directory.listFiles()?.forEach { it.delete() }
        directory.delete()
        try {
            cipher.destroyKey()
        } catch (_: Throwable) {
            // Best-effort key cleanup when erasing offline maps.
        }
    }

    private data class Index(val deviceId: String, val cards: List<OfflineTerritoryCard>)

    /** The saved maps exist but can't be read right now. */
    private class IndexUnavailable(cause: Throwable) : Exception(cause)

    /** The index for this connection, or null when none can be read now. */
    private fun index(deviceId: String): Index? = try {
        readIndex(deviceId)
    } catch (_: IndexUnavailable) {
        null
    }

    /**
     * The index for this connection; a copy from another connection, or a
     * damaged one, is erased. Throws [IndexUnavailable] for a locked phone or
     * a passing storage or Keystore error, which must not erase anything.
     */
    private fun readIndex(deviceId: String): Index? {
        val file = File(directory, INDEX_FILE)
        if (!file.exists()) return null
        val index = try {
            decodeIndex(String(cipher.decrypt(file.readBytes()), Charsets.UTF_8))
        } catch (error: Exception) {
            if (!error.isOfflineMapDamage()) throw IndexUnavailable(error)
            null
        }
        if (index == null || index.deviceId != deviceHash(deviceId)) {
            erase()
            return null
        }
        return index
    }

    /** Runs a write, reporting a locked phone or a storage failure as such. */
    private inline fun <T> storing(write: () -> T): T = try {
        write()
    } catch (error: Exception) {
        val cause = (error as? IndexUnavailable)?.cause ?: error
        if (cause is CredentialDeviceLockedException || cause.isCredentialDeviceLockedFailure()) {
            throw CredentialDeviceLockedException(cause)
        }
        // A key that can never work again would fail every later save too.
        if (cause.isOfflineMapDamage()) erase()
        throw OfflineMapStorageException(cause)
    }

    private fun writeIndex(deviceId: String, cards: List<OfflineTerritoryCard>) {
        if (cards.isEmpty()) {
            erase()
            return
        }
        val json = JSONObject()
            .put("version", 1)
            .put("device", deviceHash(deviceId))
            .put("cards", JSONArray(cards.map(::encodeCard)))
        writeAtomically(File(directory, INDEX_FILE), cipher.encrypt(json.toString().toByteArray()))
    }

    private fun imageFile(territoryId: String): File {
        // Territory IDs are server-validated, but never trust one as a path.
        val name = MessageDigest.getInstance("SHA-256")
            .digest(territoryId.toByteArray())
            .joinToString("") { "%02x".format(it) }
        return File(directory, "$IMAGE_FILE_PREFIX$name$IMAGE_FILE_SUFFIX")
    }

    private fun writeAtomically(target: File, bytes: ByteArray) = writeOfflineFileAtomically(target, bytes)

    private fun encodeCard(card: OfflineTerritoryCard): JSONObject {
        val detail = card.detail
        val map = requireNotNull(detail.mapCard)
        return JSONObject()
            .put("territoryId", detail.territoryId)
            .put("number", detail.number)
            .put("locality", detail.locality)
            .put("allocationType", detail.allocationType)
            .put("allocationPurpose", detail.allocationPurpose)
            .put("territoryType", detail.territoryType)
            .put("responsibleLabel", detail.responsibleLabel)
            .put("assignedDate", detail.assignedDate ?: JSONObject.NULL)
            .put("estimatedCompletionDate", detail.estimatedCompletionDate ?: JSONObject.NULL)
            .put("highlightedRoads", JSONArray(detail.highlightedRoads))
            .put(
                "map",
                JSONObject()
                    .put("revision", map.revision)
                    .put("byteSize", map.byteSize)
                    .put("width", map.width)
                    .put("height", map.height)
                    .put("capturedAt", map.capturedAt),
            )
            .put("savedAt", card.savedAt)
    }

    private fun decodeIndex(raw: String): Index {
        val json = JSONObject(raw)
        require(json.getInt("version") == 1) { "Unknown offline-map index" }
        val cards = json.getJSONArray("cards")
        return Index(
            deviceId = json.getString("device"),
            cards = (0 until cards.length()).map { i ->
                val card = cards.getJSONObject(i)
                val map = card.getJSONObject("map")
                val roads = card.getJSONArray("highlightedRoads")
                OfflineTerritoryCard(
                    detail = TerritoryCardDetail(
                        territoryId = card.getString("territoryId"),
                        number = card.getInt("number"),
                        locality = card.getString("locality"),
                        allocationType = card.getString("allocationType"),
                        allocationPurpose = card.getString("allocationPurpose"),
                        responsibleLabel = card.getString("responsibleLabel"),
                        assignedDate = card.optString("assignedDate").takeUnless {
                            card.isNull("assignedDate")
                        },
                        estimatedCompletionDate = card.optString("estimatedCompletionDate").takeUnless {
                            card.isNull("estimatedCompletionDate")
                        },
                        mapCard = TerritoryMapCardReference(
                            revision = map.getString("revision"),
                            byteSize = map.getInt("byteSize"),
                            width = map.getInt("width"),
                            height = map.getInt("height"),
                            capturedAt = map.getString("capturedAt"),
                        ),
                        highlightedRoads = (0 until roads.length()).map(roads::getString),
                        // Absent from a copy saved before the types, as from an older plugin.
                        territoryType = TerritoryType.fromWire(card.opt("territoryType")),
                    ),
                    savedAt = card.getString("savedAt"),
                )
            },
        )
    }

    /** Only proof that the saved maps can never be read again erases them. */
    private fun Throwable.isOfflineMapDamage(): Boolean = isPermanentOfflineDamage()

    private fun deviceHash(deviceId: String): String =
        MessageDigest.getInstance("SHA-256")
            .digest("offline-maps\u0000$deviceId".toByteArray())
            .joinToString("") { "%02x".format(it) }

    internal companion object {
        const val DIRECTORY_NAME = "offline-territory-maps"
        const val INDEX_FILE = "index.bin"
        private const val IMAGE_FILE_PREFIX = "map-"
        private const val IMAGE_FILE_SUFFIX = ".bin"

        /** Cards saved per tap, so a save stays well inside the per-phone request limit. */
        const val CARDS_PER_SAVE = 20
    }
}

/**
 * Runs [worker] across [items] with at most [concurrency] coroutines in flight.
 * When [shouldStop] returns true or [worker] throws a non-skippable exception,
 * no new items are started while already-active workers finish.
 */
internal suspend fun <T> runBoundedOfflineBatch(
    items: List<T>,
    concurrency: Int,
    shouldStop: suspend () -> Boolean = { false },
    isSkippableError: (Exception) -> Boolean = { false },
    onItemComplete: (T) -> Unit = {},
    onFatalError: (Exception) -> Unit = {},
    worker: suspend (T) -> Unit,
) {
    if (items.isEmpty()) return
    val workerCount = concurrency.coerceIn(1, items.size)
    val nextIndex = AtomicInteger(0)
    val stopRequested = AtomicBoolean(false)
    coroutineScope {
        repeat(workerCount) {
            launch {
                while (true) {
                    if (stopRequested.get() || shouldStop()) {
                        stopRequested.set(true)
                        break
                    }
                    val index = nextIndex.getAndIncrement()
                    if (index >= items.size) break
                    val item = items[index]
                    try {
                        worker(item)
                    } catch (error: kotlinx.coroutines.CancellationException) {
                        throw error
                    } catch (error: Exception) {
                        if (!isSkippableError(error)) {
                            stopRequested.set(true)
                            onFatalError(error)
                            break
                        }
                    }
                    onItemComplete(item)
                }
            }
        }
    }
}
