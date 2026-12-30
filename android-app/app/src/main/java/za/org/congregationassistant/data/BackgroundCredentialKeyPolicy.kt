package za.org.congregationassistant.data

import android.annotation.SuppressLint
import android.content.SharedPreferences
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import androidx.annotation.RequiresApi

internal enum class BackgroundCredentialAccessState {
    COMPATIBLE,
    REPAIR_REQUIRED,
}

internal enum class BackgroundCredentialKeyKind(
    val markerPreference: String,
) {
    SESSION_ENCRYPTION("session_encryption_key_policy"),
    REQUEST_SIGNING("request_signing_key_policy"),
}

/**
 * Participant credential keys remain usable after the first post-boot unlock
 * so an explicitly enabled reminder can authenticate while the screen is
 * locked. Administrator keys use the opposite policy on Android 15+: their
 * signing and storage keys are unavailable whenever the device is locked.
 * Credential-protected app storage still withholds every session until the
 * first unlock after boot.
 *
 * On Android 10-14 administrator keys use the legacy biometric policy: the
 * signing key is authentication-bound and usable only within an hour of the
 * last device unlock or credential confirmation. The platform cannot enforce
 * unlocked-device-only storage there, so legacy admin storage keys follow the
 * participant policy. The app adds no extra prompt before changes: a signed-in
 * administrator is trusted to make them. Legacy devices are auditable via the
 * app version sent at pairing time.
 *
 * Android does not expose the unlocked-device-required characteristic through
 * public KeyInfo APIs. A creation-time, mode-specific marker therefore proves
 * which policy generated an alias. Existing aliases must never be stamped
 * after the fact because their original policy cannot be verified.
 */
@SuppressLint("ApplySharedPref", "UseKtx")
internal object BackgroundCredentialKeyPolicy {
    const val USER_AUTHENTICATION_REQUIRED = false
    const val PARTICIPANT_REQUIRES_CURRENTLY_UNLOCKED_DEVICE = false
    const val ADMIN_REQUIRES_CURRENTLY_UNLOCKED_DEVICE = true

    /** Minimum SDK for legacy biometric-bound administrator keys (Android 10). */
    const val LEGACY_ADMIN_MIN_SDK = 29

    /** Authentication validity window for legacy admin signing keys. */
    const val LEGACY_AUTH_VALIDITY_SECONDS = 3600

    // The API-30 auth-parameters call below only runs when the passed sdkInt
    // is R or newer; unit tests inject sdkInt directly, so NewApi is suppressed
    // here rather than inferred from Build.VERSION.SDK_INT.
    @SuppressLint("NewApi")
    fun applyTo(
        builder: KeyGenParameterSpec.Builder,
        mode: DeviceMode,
        sdkInt: Int = Build.VERSION.SDK_INT,
        forSigning: Boolean = true,
    ): KeyGenParameterSpec.Builder {
        if (mode == DeviceMode.ADMIN && sdkInt >= Build.VERSION_CODES.VANILLA_ICE_CREAM) {
            return builder
                .setUserAuthenticationRequired(USER_AUTHENTICATION_REQUIRED)
                .setUnlockedDeviceRequired(ADMIN_REQUIRES_CURRENTLY_UNLOCKED_DEVICE)
        }
        if (mode == DeviceMode.ADMIN) {
            require(sdkInt >= LEGACY_ADMIN_MIN_SDK) {
                "WordPress-account credential keys require Android 10 or newer"
            }
            if (forSigning) {
                builder.setUserAuthenticationRequired(true)
                if (sdkInt >= Build.VERSION_CODES.R) {
                    applyModernAuthParameters(builder)
                } else {
                    @Suppress("DEPRECATION")
                    builder.setUserAuthenticationValidityDurationSeconds(
                        LEGACY_AUTH_VALIDITY_SECONDS,
                    )
                }
                builder.setInvalidatedByBiometricEnrollment(true)
            }
            return builder.setUnlockedDeviceRequired(
                PARTICIPANT_REQUIRES_CURRENTLY_UNLOCKED_DEVICE,
            )
        }
        return builder
            .setUserAuthenticationRequired(USER_AUTHENTICATION_REQUIRED)
            .setUnlockedDeviceRequired(PARTICIPANT_REQUIRES_CURRENTLY_UNLOCKED_DEVICE)
    }

    @RequiresApi(Build.VERSION_CODES.R)
    private fun applyModernAuthParameters(
        builder: KeyGenParameterSpec.Builder,
    ) {
        builder.setUserAuthenticationParameters(
            LEGACY_AUTH_VALIDITY_SECONDS,
            KeyProperties.AUTH_BIOMETRIC_STRONG or KeyProperties.AUTH_DEVICE_CREDENTIAL,
        )
    }

    fun accessState(
        sdkInt: Int,
        aliasExists: Boolean,
        marker: String?,
        mode: DeviceMode,
    ): BackgroundCredentialAccessState {
        if (!aliasExists) return BackgroundCredentialAccessState.REPAIR_REQUIRED
        if (mode == DeviceMode.ADMIN) {
            // Android 15+ requires the unlocked-device-only marker. Android
            // 10-14 accepts the legacy biometric-bound marker instead; a
            // hardened key is never accepted below its platform and a legacy
            // key is never promoted without a secure re-pair.
            if (sdkInt >= Build.VERSION_CODES.VANILLA_ICE_CREAM) {
                return if (marker == ADMIN_COMPATIBLE_MARKER) {
                    BackgroundCredentialAccessState.COMPATIBLE
                } else {
                    BackgroundCredentialAccessState.REPAIR_REQUIRED
                }
            }
            return if (
                sdkInt >= LEGACY_ADMIN_MIN_SDK &&
                marker == ADMIN_LEGACY_COMPATIBLE_MARKER
            ) {
                BackgroundCredentialAccessState.COMPATIBLE
            } else {
                BackgroundCredentialAccessState.REPAIR_REQUIRED
            }
        }
        if (sdkInt < Build.VERSION_CODES.VANILLA_ICE_CREAM) {
            // The earlier app never enabled unlocked-device-only keys below
            // Android 15, so legacy participant aliases remain safe there.
            return BackgroundCredentialAccessState.COMPATIBLE
        }
        return if (marker == PARTICIPANT_COMPATIBLE_MARKER) {
            BackgroundCredentialAccessState.COMPATIBLE
        } else {
            BackgroundCredentialAccessState.REPAIR_REQUIRED
        }
    }

    fun foregroundKeyUseAllowed(
        mode: DeviceMode,
        aliasExists: Boolean,
        backgroundAccessState: BackgroundCredentialAccessState,
    ): Boolean =
        aliasExists &&
            (
                mode == DeviceMode.PARTICIPANT ||
                    backgroundAccessState == BackgroundCredentialAccessState.COMPATIBLE
                )

    fun accessState(
        preferences: SharedPreferences,
        keyKind: BackgroundCredentialKeyKind,
        aliasExists: Boolean,
        mode: DeviceMode,
        sdkInt: Int = Build.VERSION.SDK_INT,
    ): BackgroundCredentialAccessState =
        accessState(
            sdkInt = sdkInt,
            aliasExists = aliasExists,
            marker = preferences.safeMarker(keyKind.markerPreference),
            mode = mode,
        )

    fun recordNewCompatibleKey(
        preferences: SharedPreferences,
        keyKind: BackgroundCredentialKeyKind,
        mode: DeviceMode,
        sdkInt: Int = Build.VERSION.SDK_INT,
    ): Boolean =
        // The new alias is not eligible for background use until this marker
        // is durably committed; apply() cannot report that guarantee.
        preferences.edit()
            .putString(
                keyKind.markerPreference,
                when (mode) {
                    DeviceMode.PARTICIPANT -> PARTICIPANT_COMPATIBLE_MARKER
                    DeviceMode.ADMIN ->
                        if (sdkInt >= Build.VERSION_CODES.VANILLA_ICE_CREAM) {
                            ADMIN_COMPATIBLE_MARKER
                        } else {
                            ADMIN_LEGACY_COMPATIBLE_MARKER
                        }
                },
            )
            .commit()

    fun clearMarker(
        preferences: SharedPreferences,
        keyKind: BackgroundCredentialKeyKind,
    ): Boolean =
        // Destructive credential cleanup also needs a confirmed disk result.
        preferences.edit()
            .remove(keyKind.markerPreference)
            .commit()

    private fun SharedPreferences.safeMarker(key: String): String? =
        try {
            getString(key, null)
        } catch (_: ClassCastException) {
            null
        }

    internal const val PARTICIPANT_COMPATIBLE_MARKER = "background-compatible-v1"
    internal const val ADMIN_COMPATIBLE_MARKER = "admin-unlocked-v2"
    internal const val ADMIN_LEGACY_COMPATIBLE_MARKER = "admin-biometric-v1"
}
