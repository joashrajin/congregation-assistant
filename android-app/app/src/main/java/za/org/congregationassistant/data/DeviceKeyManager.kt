package za.org.congregationassistant.data

import android.content.Context
import android.content.SharedPreferences
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.security.keystore.StrongBoxUnavailableException
import java.security.KeyPairGenerator
import java.security.KeyStore
import java.security.Signature
import java.security.spec.ECGenParameterSpec
import java.util.Base64

internal interface MobileSigningKey {
    fun publicKeyBase64(mode: DeviceMode): String

    fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray

    fun backgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState =
        BackgroundCredentialAccessState.COMPATIBLE

    fun cachedBackgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState? =
        backgroundCredentialAccessState(mode)

    fun reset()
}

internal interface SigningKeyBackend {
    fun aliasExists(): Boolean

    fun publicKeyEncoded(): ByteArray?

    fun sign(bytes: ByteArray): ByteArray

    fun generateKeyPair(mode: DeviceMode, strongBox: Boolean)

    fun deleteKey()
}

internal class DeviceKeyManager internal constructor(
    private val preferences: SharedPreferences,
    private val sdkInt: Int,
    private val backend: SigningKeyBackend,
) : MobileSigningKey {
    constructor(context: Context) : this(
        preferences = context.applicationContext.getSharedPreferences(
            SecureSessionStore.PREFERENCES,
            Context.MODE_PRIVATE,
        ),
        sdkInt = Build.VERSION.SDK_INT,
        backend = AndroidKeyStoreSigningKeyBackend(),
    )

    private data class CachedAccessState(
        val mode: DeviceMode,
        val state: BackgroundCredentialAccessState,
    )

    @Volatile
    private var cachedAccessState: CachedAccessState? = null

    @Synchronized
    override fun publicKeyBase64(mode: DeviceMode): String {
        ensurePairingKey(mode)
        val encoded = backend.publicKeyEncoded()
            ?: error("The device signing key is unavailable")
        return Base64.getEncoder().encodeToString(encoded)
    }

    @Synchronized
    override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray {
        requireUsableExistingKey(mode)
        return try {
            backend.sign(bytes)
        } catch (error: Exception) {
            if (error.isCredentialDeviceLockedFailure()) {
                throw CredentialDeviceLockedException(error)
            }
            throw error
        }
    }

    @Synchronized
    override fun backgroundCredentialAccessState(
        mode: DeviceMode,
    ): BackgroundCredentialAccessState {
        return try {
            val aliasExists = backend.aliasExists()
            BackgroundCredentialKeyPolicy.accessState(
                preferences = preferences,
                keyKind = BackgroundCredentialKeyKind.REQUEST_SIGNING,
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
        val cached = cachedAccessState
        return if (cached?.mode == mode) cached.state else null
    }

    @Synchronized
    override fun reset() {
        cachedAccessState = null
        var failure: Throwable? = null
        try {
            backend.deleteKey()
        } catch (error: Throwable) {
            failure = error
        }
        try {
            check(
                BackgroundCredentialKeyPolicy.clearMarker(
                    preferences,
                    BackgroundCredentialKeyKind.REQUEST_SIGNING,
                ),
            ) {
                "The device-key policy marker could not be removed"
            }
        } catch (error: Throwable) {
            if (failure == null) {
                failure = error
            } else {
                failure.addSuppressed(error)
            }
        }
        failure?.let { throw it }
    }

    private fun ensurePairingKey(mode: DeviceMode) {
        if (
            backgroundCredentialAccessState(mode) ==
            BackgroundCredentialAccessState.COMPATIBLE &&
            runCatching { backend.publicKeyEncoded() }.getOrNull() != null
        ) {
            return
        }
        // Pairing has not yet consumed the server grant. A provisional key
        // generated for the other mode must never be reused with a weaker
        // policy, so replace it before constructing the request.
        reset()
        try {
            generate(mode, strongBox = true)
            return
        } catch (_: StrongBoxUnavailableException) {
            reset()
        } catch (_: java.security.ProviderException) {
            reset()
        }
        generate(mode, strongBox = false)
    }

    /**
     * Refuses to sign without a usable key. A key that is not found, or a failed
     * look-up, leaves the remembered answer as it was: it may be a moment's
     * failure, and forgetting a good answer would hide the screens at the next
     * tap, with what was typed on them. A key that has really gone signs nothing,
     * and [backgroundCredentialAccessState] says so on the next return to the app.
     */
    private fun requireUsableExistingKey(mode: DeviceMode) {
        val aliasExists = try {
            backend.aliasExists()
        } catch (_: Exception) {
            false
        }
        val accessState = try {
            BackgroundCredentialKeyPolicy.accessState(
                preferences = preferences,
                keyKind = BackgroundCredentialKeyKind.REQUEST_SIGNING,
                aliasExists = aliasExists,
                mode = mode,
                sdkInt = sdkInt,
            ).also { if (aliasExists) cachedAccessState = CachedAccessState(mode, it) }
        } catch (_: Exception) {
            BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
        check(
            BackgroundCredentialKeyPolicy.foregroundKeyUseAllowed(
                mode = mode,
                aliasExists = aliasExists,
                backgroundAccessState = accessState,
            ),
        ) {
            "The device signing key requires a secure re-pair"
        }
    }

    private fun generate(
        mode: DeviceMode,
        strongBox: Boolean,
    ) {
        cachedAccessState = null
        backend.generateKeyPair(mode, strongBox)
        if (
            !BackgroundCredentialKeyPolicy.recordNewCompatibleKey(
                preferences,
                BackgroundCredentialKeyKind.REQUEST_SIGNING,
                mode,
                sdkInt = sdkInt,
            )
        ) {
            try {
                backend.deleteKey()
            } catch (_: Throwable) {
                // Best-effort cleanup before propagating the policy storage failure.
            }
            throw IllegalStateException("The device-key policy could not be stored")
        }
        cachedAccessState = CachedAccessState(mode, BackgroundCredentialAccessState.COMPATIBLE)
    }

    private class AndroidKeyStoreSigningKeyBackend : SigningKeyBackend {
        private val keyStore: KeyStore = KeyStore.getInstance(KEYSTORE).apply { load(null) }

        override fun aliasExists(): Boolean = keyStore.containsAlias(SIGNING_ALIAS)

        override fun publicKeyEncoded(): ByteArray? =
            keyStore.getCertificate(SIGNING_ALIAS)?.publicKey?.encoded

        override fun sign(bytes: ByteArray): ByteArray {
            val privateKey = keyStore.getKey(SIGNING_ALIAS, null)
                ?: error("The device signing key is unavailable")
            return Signature.getInstance("SHA256withECDSA").run {
                initSign(privateKey as java.security.PrivateKey)
                update(bytes)
                sign()
            }
        }

        override fun generateKeyPair(mode: DeviceMode, strongBox: Boolean) {
            val builder = KeyGenParameterSpec.Builder(
                SIGNING_ALIAS,
                KeyProperties.PURPOSE_SIGN or KeyProperties.PURPOSE_VERIFY,
            )
                .setAlgorithmParameterSpec(ECGenParameterSpec("secp256r1"))
                .setDigests(KeyProperties.DIGEST_SHA256)
            BackgroundCredentialKeyPolicy.applyTo(builder, mode)
            if (strongBox) {
                builder.setIsStrongBoxBacked(true)
            }
            KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, KEYSTORE).run {
                initialize(builder.build())
                generateKeyPair()
            }
        }

        override fun deleteKey() {
            if (keyStore.containsAlias(SIGNING_ALIAS)) {
                keyStore.deleteEntry(SIGNING_ALIAS)
            }
        }
    }

    companion object {
        private const val KEYSTORE = "AndroidKeyStore"
        private const val SIGNING_ALIAS = "clm_mobile_signing_v1"
    }
}
