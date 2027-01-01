package za.org.congregationassistant.data

import android.annotation.SuppressLint
import android.app.KeyguardManager
import android.content.Context
import android.content.SharedPreferences
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import org.json.JSONObject
import java.security.KeyStore
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec

internal data class MobileSessionOwnership(
    val session: MobileSession,
    val epoch: Long,
)

internal data class OwnedSessionClearResult(
    val ownershipMatched: Boolean,
    val failure: Throwable? = null,
)

internal enum class MobileRecoveryReason(
    val storedValue: String,
) {
    PAIRING("pairing"),
    REFRESH("refresh"),
    DISCONNECT("disconnect"),
    UNKNOWN("unknown"),
    ;

    companion object {
        fun fromStoredValue(value: String): MobileRecoveryReason =
            entries.firstOrNull { it.storedValue == value } ?: UNKNOWN
    }
}

internal interface MobileSessionStore {
    fun save(session: MobileSession)

    fun load(): MobileSession?

    fun loadWithOwnership(): MobileSessionOwnership?

    fun currentOwnerEpoch(): Long? = loadWithOwnership()?.epoch

    fun isCurrentOwner(ownership: MobileSessionOwnership): Boolean =
        currentOwnerEpoch() == ownership.epoch

    fun replaceIfOwned(
        ownership: MobileSessionOwnership,
        session: MobileSession,
    ): Boolean

    fun backgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState =
        BackgroundCredentialAccessState.COMPATIBLE

    fun cachedBackgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState? =
        backgroundCredentialAccessState(mode)

    fun clear(deleteKey: Boolean = false)

    fun clearIfOwned(
        ownership: MobileSessionOwnership,
        deleteKey: Boolean = false,
    ): OwnedSessionClearResult

    fun clearIfOwnerEpoch(
        ownerEpoch: Long,
        deleteKey: Boolean = false,
    ): OwnedSessionClearResult {
        val current = loadWithOwnership()
            ?: return OwnedSessionClearResult(ownershipMatched = false)
        if (current.epoch != ownerEpoch) {
            return OwnedSessionClearResult(ownershipMatched = false)
        }
        return clearIfOwned(current, deleteKey)
    }

    fun hasPairingInProgress(): Boolean = false

    fun markPairingStarted(): Boolean = true

    fun cancelPairing(): Boolean = true

    fun hasRefreshInProgress(): Boolean = false

    fun recoveryRequiredReason(): MobileRecoveryReason?

    fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean

    fun markRecoveryRequiredIfOwned(
        ownership: MobileSessionOwnership,
        reason: MobileRecoveryReason,
    ): Boolean {
        if (!isCurrentOwner(ownership)) return false
        return markRecoveryRequired(reason)
    }

    fun markRecoveryRequiredIfOwnerEpoch(
        ownerEpoch: Long,
        reason: MobileRecoveryReason,
    ): Boolean {
        val ownership = loadWithOwnership()
            ?.takeIf { it.epoch == ownerEpoch }
            ?: return false
        return markRecoveryRequiredIfOwned(ownership, reason)
    }

    fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean

    fun markRefreshStarted(ownership: MobileSessionOwnership): Boolean

    fun cancelRefresh(ownership: MobileSessionOwnership): Boolean

    /**
     * Drops any decrypted copy of the session this store keeps in memory, so
     * the next read goes back to the encrypted envelope and its Keystore key.
     * Stored credentials are not touched.
     */
    fun forgetDecryptedSession() {}
}

/**
 * The Keystore holds no storage key for the credential envelope: the answer
 * to asking for the key was "none", not an error. An IllegalStateException,
 * as it was before it had a name, so a cold read still treats it as
 * permanent damage.
 */
internal class SessionStorageKeyMissingException :
    IllegalStateException("The credential encryption key is unavailable")

internal interface SessionEnvelopeCipher {
    fun encrypt(session: MobileSession, newPairing: Boolean): String

    fun decrypt(encoded: String): MobileSession

    fun aliasExists(): Boolean

    fun deleteKey()
}

// Credential rotation needs the boolean result from synchronous commit();
// SharedPreferences.edit KTX deliberately hides that durability result.
@SuppressLint("UseKtx")
internal class SecureSessionStore internal constructor(
    private val preferences: SharedPreferences,
    private val sdkInt: Int,
    private val isDeviceLocked: () -> Boolean,
    private val envelopeCipher: SessionEnvelopeCipher,
) : MobileSessionStore {
    constructor(context: Context) : this(
        preferences = context.getSharedPreferences(PREFERENCES, Context.MODE_PRIVATE),
        sdkInt = Build.VERSION.SDK_INT,
        isDeviceLocked = keyguardLockedCheck(context),
        envelopeCipher = KeystoreSessionEnvelopeCipher(
            preferences = context.getSharedPreferences(PREFERENCES, Context.MODE_PRIVATE),
        ),
    )

    /**
     * The decrypted session of the envelope currently stored, kept in process
     * memory so that a burst of requests decrypts once instead of once each.
     * It is served only while the stored envelope and owner epoch still match,
     * and is dropped by clear (disconnect, revoke, owner change, damaged or
     * invalidated key), replaced by save, and never written or logged.
     *
     * It is not a security boundary of its own. On an Android 15+
     * administrator phone the copy is dropped on the first read after
     * Keyguard reports the phone locked, or as soon as the signing key
     * refuses to sign for that reason ([forgetDecryptedSession]); nothing
     * clears it at the moment of locking. The hardware gate while locked is
     * the signing key, without which the tokens cannot authenticate a request.
     */
    private data class CachedSession(
        val ownership: MobileSessionOwnership,
        val encodedEnvelope: String,
    )

    private data class CachedAccessState(
        val mode: DeviceMode,
        val state: BackgroundCredentialAccessState,
    )

    @Volatile
    private var invalidated = false

    @Volatile
    private var cachedSession: CachedSession? = null

    @Volatile
    private var cachedAccessState: CachedAccessState? = null

    @Synchronized
    override fun save(session: MobileSession) {
        saveLocked(
            session = session,
            ownerEpoch = nextOwnerEpoch(storedOwnerEpoch()),
            clearRecoveryRequired = true,
            newPairing = true,
        )
    }

    @Synchronized
    override fun replaceIfOwned(
        ownership: MobileSessionOwnership,
        session: MobileSession,
    ): Boolean {
        if (!exactOwnershipMatches(ownership)) return false
        saveLocked(
            session = session,
            ownerEpoch = ownership.epoch,
            clearRecoveryRequired = false,
            newPairing = false,
        )
        return true
    }

    private fun saveLocked(
        session: MobileSession,
        ownerEpoch: Long,
        clearRecoveryRequired: Boolean,
        newPairing: Boolean,
    ) {
        val encoded = envelopeCipher.encrypt(session, newPairing)
        // Commit synchronously: a refresh token is single-use, so its rotated
        // replacement and journal cleanup must reach storage atomically before
        // the request is considered done.
        val editor =
            preferences.edit()
                .putString(SESSION, encoded)
                .putLong(SESSION_OWNER_EPOCH, ownerEpoch)
                .remove(PAIRING_IN_PROGRESS)
                .remove(REFRESH_IN_PROGRESS)
        if (clearRecoveryRequired) {
            editor.remove(RECOVERY_REQUIRED)
        }
        val saved = editor.commit()
        check(saved) { "The mobile credentials could not be stored securely" }
        cachedSession = CachedSession(
            ownership = MobileSessionOwnership(
                session = session,
                epoch = ownerEpoch,
            ),
            encodedEnvelope = encoded,
        )
        cachedAccessState = CachedAccessState(
            mode = session.mode,
            state = BackgroundCredentialKeyPolicy.accessState(
                preferences = preferences,
                keyKind = BackgroundCredentialKeyKind.SESSION_ENCRYPTION,
                aliasExists = true,
                mode = session.mode,
                sdkInt = sdkInt,
            ),
        )
        invalidated = false
    }

    @Synchronized
    override fun hasPairingInProgress(): Boolean = try {
        preferences.getBoolean(PAIRING_IN_PROGRESS, false)
    } catch (_: ClassCastException) {
        // A malformed marker is also an interrupted pairing. The provisional
        // signing key must be erased before another grant can be submitted.
        true
    }

    @Synchronized
    override fun markPairingStarted(): Boolean {
        val marked = preferences.edit()
            .putBoolean(PAIRING_IN_PROGRESS, true)
            .commit()
        check(marked) { "The pairing request could not be journaled securely" }
        return true
    }

    @Synchronized
    override fun cancelPairing(): Boolean {
        val cleared = preferences.edit()
            .remove(PAIRING_IN_PROGRESS)
            .commit()
        check(cleared) { "The pairing request journal could not be cleared securely" }
        return true
    }

    @Synchronized
    override fun hasRefreshInProgress(): Boolean = try {
        preferences.getBoolean(REFRESH_IN_PROGRESS, false)
    } catch (_: ClassCastException) {
        // Treat malformed journal state as an interrupted refresh so the caller
        // erases the complete local connection instead of loading credentials.
        true
    }

    @Synchronized
    override fun recoveryRequiredReason(): MobileRecoveryReason? = try {
        preferences.getString(RECOVERY_REQUIRED, null)
            ?.let(MobileRecoveryReason::fromStoredValue)
    } catch (_: ClassCastException) {
        MobileRecoveryReason.UNKNOWN
    }

    @Synchronized
    override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
        val marked = preferences.edit()
            .putString(RECOVERY_REQUIRED, reason.storedValue)
            .commit()
        check(marked) { "The mobile recovery warning could not be stored securely" }
        return true
    }

    @Synchronized
    override fun markRecoveryRequiredIfOwned(
        ownership: MobileSessionOwnership,
        reason: MobileRecoveryReason,
    ): Boolean {
        if (!ownerEpochMatches(ownership)) return false
        return markRecoveryRequired(reason)
    }

    @Synchronized
    override fun markRecoveryRequiredIfOwnerEpoch(
        ownerEpoch: Long,
        reason: MobileRecoveryReason,
    ): Boolean {
        if (
            invalidated ||
            !preferences.contains(SESSION) ||
            storedOwnerEpoch() != ownerEpoch
        ) {
            return false
        }
        return markRecoveryRequired(reason)
    }

    @Synchronized
    override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
        if (recoveryRequiredReason() != reason) return false
        val cleared = preferences.edit()
            .remove(RECOVERY_REQUIRED)
            .commit()
        check(cleared) { "The mobile recovery warning could not be cleared securely" }
        return true
    }

    @Synchronized
    override fun markRefreshStarted(
        ownership: MobileSessionOwnership,
    ): Boolean {
        // A renewal spends the one-use token and must then seal its replacement
        // with the storage key. If Android dropped that key while the session
        // was held in memory, the replacement could never be saved. So when the
        // Keystore says the key is gone, the stored envelope is opened once to
        // find out, before anything is journaled or sent.
        val cached = cachedSession
        if (cached != null && storageKeyReportedMissing()) {
            when (probeStorageKey(cached.encodedEnvelope)) {
                // The answer was wrong: the key opens the envelope.
                StorageKeyProbe.WORKS -> Unit
                // Proof the key is gone: forget the copy, so the check below
                // reads the envelope the way a cold start does and erases a
                // connection that can no longer be kept.
                StorageKeyProbe.MISSING -> {
                    cachedSession = null
                    cachedAccessState = null
                }
                // The Keystore is failing, which Android also reports as "no
                // such key". That may pass, so nothing is erased and nothing
                // is sent: the caller's next attempt asks again. (A cold start
                // in that state still erases, as it always has.)
                StorageKeyProbe.UNKNOWN -> return false
            }
        }
        if (!exactOwnershipMatches(ownership)) return false
        val marked = preferences.edit()
            .putBoolean(REFRESH_IN_PROGRESS, true)
            .commit()
        check(marked) { "The credential refresh could not be journaled securely" }
        return true
    }

    @Synchronized
    override fun cancelRefresh(
        ownership: MobileSessionOwnership,
    ): Boolean {
        // The signing key can become unavailable after the journal is written
        // if an administrator locks the phone. The durable epoch proves
        // ownership without decrypting the now-locked credential envelope.
        if (!ownerEpochMatches(ownership)) return false
        val cleared = preferences.edit()
            .remove(REFRESH_IN_PROGRESS)
            .commit()
        check(cleared) { "The credential refresh journal could not be cleared securely" }
        return true
    }

    override fun load(): MobileSession? = loadWithOwnership()?.session

    override fun loadWithOwnership(): MobileSessionOwnership? {
        readWarmOwnership()?.let { return it }
        return loadWithOwnershipLocked()
    }

    override fun forgetDecryptedSession() {
        cachedSession = null
    }

    @Synchronized
    override fun currentOwnerEpoch(): Long? =
        storedOwnerEpoch().takeIf {
            !invalidated && preferences.contains(SESSION)
        }

    @Synchronized
    override fun isCurrentOwner(ownership: MobileSessionOwnership): Boolean =
        ownerEpochMatches(ownership)

    private fun readWarmOwnership(): MobileSessionOwnership? {
        val cached = cachedSession ?: return null
        if (invalidated) return null
        if (requiresUnlockedDeviceCheck(cached.ownership.session.mode) && isDeviceLocked()) {
            cachedSession = null
            return null
        }
        val storedEncoded = try {
            preferences.getString(SESSION, null)
        } catch (_: ClassCastException) {
            return null
        }
        if (
            storedEncoded != cached.encodedEnvelope ||
            storedOwnerEpoch() != cached.ownership.epoch
        ) {
            return null
        }
        if (invalidated) return null
        return cached.ownership
    }

    /** True only when the Keystore says, twice, that the alias is gone; a failed check proves nothing. */
    private fun storageKeyReportedMissing(): Boolean =
        try {
            !envelopeCipher.aliasExists() && !envelopeCipher.aliasExists()
        } catch (_: Exception) {
            false
        }

    private enum class StorageKeyProbe { WORKS, MISSING, UNKNOWN }

    /**
     * Opens the stored envelope without erasing anything. Only the cipher's
     * own "there is no key" answer, with the alias still reported gone, counts
     * as missing; every other failure may be a passing Keystore error.
     */
    private fun probeStorageKey(encoded: String): StorageKeyProbe =
        try {
            envelopeCipher.decrypt(encoded)
            StorageKeyProbe.WORKS
        } catch (_: SessionStorageKeyMissingException) {
            if (storageKeyReportedMissing()) StorageKeyProbe.MISSING else StorageKeyProbe.UNKNOWN
        } catch (_: Exception) {
            StorageKeyProbe.UNKNOWN
        }

    private fun requiresUnlockedDeviceCheck(mode: DeviceMode): Boolean =
        sdkInt >= Build.VERSION_CODES.VANILLA_ICE_CREAM && mode == DeviceMode.ADMIN

    @Synchronized
    private fun loadWithOwnershipLocked(): MobileSessionOwnership? {
        if (invalidated) return null
        readWarmOwnership()?.let { return it }
        return try {
            val encoded = preferences.getString(SESSION, null) ?: run {
                cachedSession = null
                return null
            }
            val session = envelopeCipher.decrypt(encoded)
            val ownership = MobileSessionOwnership(
                session = session,
                epoch = storedOwnerEpoch(),
            )
            if (!requiresUnlockedDeviceCheck(session.mode) || !isDeviceLocked()) {
                cachedSession = CachedSession(
                    ownership = ownership,
                    encodedEnvelope = encoded,
                )
            }
            ownership
        } catch (error: Exception) {
            if (error is CredentialDeviceLockedException) {
                throw error
            }
            if (error.isCredentialDeviceLockedFailure()) {
                throw CredentialDeviceLockedException(error)
            }
            if (error.isPermanentSessionDamage()) {
                clearLocked(deleteKey = true)
            }
            null
        }
    }

    private fun Throwable.isPermanentSessionDamage(): Boolean =
        isPermanentOfflineDamage() ||
            this is ClassCastException ||
            this is IllegalStateException

    @Synchronized
    override fun backgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState {
        return try {
            val aliasExists = envelopeCipher.aliasExists()
            BackgroundCredentialKeyPolicy.accessState(
                preferences = preferences,
                keyKind = BackgroundCredentialKeyKind.SESSION_ENCRYPTION,
                aliasExists = aliasExists,
                mode = mode,
                sdkInt = sdkInt,
            ).also {
                // Only an answer about a key that was found is kept. Android also
                // says "no such key" while its Keystore is failing for a moment.
                cachedAccessState = if (aliasExists) CachedAccessState(mode, it) else null
            }
        } catch (_: Exception) {
            cachedAccessState = null
            BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
    }

    override fun cachedBackgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState? {
        if (invalidated) return null
        val cached = cachedAccessState
        return if (cached?.mode == mode) cached.state else null
    }

    @Synchronized
    override fun clear(deleteKey: Boolean) {
        clearLocked(deleteKey)?.let { throw it }
    }

    @Synchronized
    override fun clearIfOwned(
        ownership: MobileSessionOwnership,
        deleteKey: Boolean,
    ): OwnedSessionClearResult =
        clearIfOwnerEpoch(ownership.epoch, deleteKey)

    @Synchronized
    override fun clearIfOwnerEpoch(
        ownerEpoch: Long,
        deleteKey: Boolean,
    ): OwnedSessionClearResult {
        if (
            invalidated ||
            !preferences.contains(SESSION) ||
            storedOwnerEpoch() != ownerEpoch
        ) {
            return OwnedSessionClearResult(ownershipMatched = false)
        }
        return OwnedSessionClearResult(
            ownershipMatched = true,
            failure = clearLocked(deleteKey),
        )
    }

    private fun clearLocked(deleteKey: Boolean): Throwable? {
        // Stop this process from ever presenting a credential that may already
        // have been rotated, even if durable preference cleanup fails.
        invalidated = true
        cachedSession = null
        cachedAccessState = null
        var failure: Throwable? = null
        try {
            // Destroy the decryption key first. Even if preference I/O then
            // fails or the process dies, any leftover ciphertext is unusable.
            if (deleteKey) {
                envelopeCipher.deleteKey()
            }
        } catch (error: Throwable) {
            failure = error
        }
        try {
            check(
                preferences.edit()
                    .remove(SESSION)
                    .remove(REFRESH_IN_PROGRESS)
                    .remove(BackgroundCredentialKeyKind.SESSION_ENCRYPTION.markerPreference)
                    .putLong(SESSION_OWNER_EPOCH, nextOwnerEpoch(storedOwnerEpoch()))
                    .commit(),
            ) {
                "The mobile credentials could not be removed securely"
            }
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        return failure
    }

    private fun exactOwnershipMatches(
        ownership: MobileSessionOwnership,
    ): Boolean {
        if (!ownerEpochMatches(ownership)) return false
        return loadWithOwnershipLocked()?.session == ownership.session
    }

    private fun ownerEpochMatches(
        ownership: MobileSessionOwnership,
    ): Boolean =
        !invalidated &&
            preferences.contains(SESSION) &&
            storedOwnerEpoch() == ownership.epoch

    private fun storedOwnerEpoch(): Long =
        try {
            preferences.getLong(SESSION_OWNER_EPOCH, LEGACY_OWNER_EPOCH)
        } catch (_: ClassCastException) {
            LEGACY_OWNER_EPOCH
        }

    private class KeystoreSessionEnvelopeCipher(
        private val preferences: SharedPreferences,
    ) : SessionEnvelopeCipher {
        private val keyStore = KeyStore.getInstance(KEYSTORE).apply { load(null) }

        override fun encrypt(session: MobileSession, newPairing: Boolean): String {
            val plaintext = CanonicalJson.encode(
                mapOf(
                    "server" to session.server,
                    "deviceId" to session.deviceId,
                    "mode" to session.mode.name.lowercase(),
                    "scopes" to session.scopes,
                    "accessToken" to session.accessToken,
                    "accessExpiresAt" to session.accessExpiresAt,
                    "refreshToken" to session.refreshToken,
                    "refreshExpiresAt" to session.refreshExpiresAt,
                ),
            ).toByteArray(Charsets.UTF_8)
            val envelope = try {
                val cipher = Cipher.getInstance(TRANSFORMATION).apply {
                    init(Cipher.ENCRYPT_MODE, storageKeyForSave(session.mode, newPairing))
                }
                val encrypted = cipher.doFinal(plaintext)
                byteArrayOf(cipher.iv.size.toByte()) + cipher.iv + encrypted
            } finally {
                plaintext.fill(0)
            }
            return Base64.encodeToString(envelope, Base64.NO_WRAP)
        }

        override fun decrypt(encoded: String): MobileSession {
            val envelope = Base64.decode(encoded, Base64.NO_WRAP)
            val ivLength = envelope.firstOrNull()?.toInt()?.and(0xff)
                ?: error("The credential envelope is empty")
            require(ivLength in 12..16 && envelope.size > ivLength + 1)
            val iv = envelope.copyOfRange(1, 1 + ivLength)
            val ciphertext = envelope.copyOfRange(1 + ivLength, envelope.size)
            val key = keyStore.getKey(STORAGE_ALIAS, null) as? SecretKey
                ?: throw SessionStorageKeyMissingException()
            val cipher = Cipher.getInstance(TRANSFORMATION).apply {
                init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, iv))
            }
            val decrypted = cipher.doFinal(ciphertext)
            val json = try {
                JSONObject(decrypted.toString(Charsets.UTF_8))
            } finally {
                decrypted.fill(0)
            }
            return MobileSession(
                server = json.getString("server"),
                deviceId = json.getString("deviceId"),
                mode = DeviceMode.fromWire(json.getString("mode")),
                scopes = json.getJSONArray("scopes").toStringList(),
                accessToken = json.getString("accessToken"),
                accessExpiresAt = json.getString("accessExpiresAt"),
                refreshToken = json.getString("refreshToken"),
                refreshExpiresAt = json.getString("refreshExpiresAt"),
            )
        }

        override fun aliasExists(): Boolean = keyStore.containsAlias(STORAGE_ALIAS)

        override fun deleteKey() {
            if (keyStore.containsAlias(STORAGE_ALIAS)) {
                keyStore.deleteEntry(STORAGE_ALIAS)
            }
        }

        /**
         * The key a new credential envelope is sealed with. A new pairing replaces
         * whatever envelope is stored, including one a passing Keystore error left
         * unreadable, so it may replace the key too; a refresh may not.
         */
        private fun storageKeyForSave(mode: DeviceMode, newPairing: Boolean): SecretKey {
            val existing = keyStore.getKey(STORAGE_ALIAS, null) as? SecretKey
            val accessState = try {
                BackgroundCredentialKeyPolicy.accessState(
                    preferences = preferences,
                    keyKind = BackgroundCredentialKeyKind.SESSION_ENCRYPTION,
                    aliasExists = keyStore.containsAlias(STORAGE_ALIAS),
                    mode = mode,
                )
            } catch (_: Exception) {
                BackgroundCredentialAccessState.REPAIR_REQUIRED
            }
            val hasStoredSession = !newPairing && preferences.contains(SESSION)
            val canReuseExisting = if (hasStoredSession) {
                BackgroundCredentialKeyPolicy.foregroundKeyUseAllowed(
                    mode = mode,
                    aliasExists = existing != null,
                    backgroundAccessState = accessState,
                )
            } else {
                accessState == BackgroundCredentialAccessState.COMPATIBLE
            }
            if (existing != null && canReuseExisting) {
                return existing
            }
            // Replacing a mismatched key is safe only before the first credential
            // envelope is stored. During refresh, replacement would destroy the
            // active session after the server may already have rotated its token.
            check(!hasStoredSession) {
                "The credential encryption key requires a secure re-pair"
            }
            if (keyStore.containsAlias(STORAGE_ALIAS)) {
                keyStore.deleteEntry(STORAGE_ALIAS)
            }
            check(
                BackgroundCredentialKeyPolicy.clearMarker(
                    preferences,
                    BackgroundCredentialKeyKind.SESSION_ENCRYPTION,
                ),
            ) {
                "The credential-key policy marker could not be replaced"
            }
            val builder = KeyGenParameterSpec.Builder(
                STORAGE_ALIAS,
                KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT,
            )
                .setKeySize(256)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setRandomizedEncryptionRequired(true)
            BackgroundCredentialKeyPolicy.applyTo(builder, mode, forSigning = false)
            val generated = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, KEYSTORE).run {
                init(builder.build())
                generateKey()
            }
            if (
                !BackgroundCredentialKeyPolicy.recordNewCompatibleKey(
                    preferences,
                    BackgroundCredentialKeyKind.SESSION_ENCRYPTION,
                    mode,
                )
            ) {
                try {
                    keyStore.deleteEntry(STORAGE_ALIAS)
                } catch (_: Throwable) {
                    // Best-effort cleanup before propagating the policy storage failure.
                }
                throw IllegalStateException("The credential-key policy could not be stored")
            }
            return generated
        }
    }

    companion object {
        internal const val PREFERENCES = "clm_secure_session"
        private const val SESSION = "encrypted_session_v1"
        private const val SESSION_OWNER_EPOCH = "session_owner_epoch_v1"
        private const val PAIRING_IN_PROGRESS = "pairing_in_progress_v1"
        private const val REFRESH_IN_PROGRESS = "refresh_in_progress_v1"
        private const val RECOVERY_REQUIRED = "recovery_required_v1"
        private const val KEYSTORE = "AndroidKeyStore"
        private const val STORAGE_ALIAS = "clm_mobile_storage_v1"
        private const val TRANSFORMATION = "AES/GCM/NoPadding"
        private const val LEGACY_OWNER_EPOCH = 0L
        private const val FIRST_OWNER_EPOCH = 1L

        private fun keyguardLockedCheck(context: Context): () -> Boolean {
            val keyguardManager = context.getSystemService(KeyguardManager::class.java)
            return { keyguardManager?.isDeviceLocked ?: true }
        }

        private fun nextOwnerEpoch(current: Long): Long =
            if (current == Long.MAX_VALUE) FIRST_OWNER_EPOCH else current + 1L
    }
}
