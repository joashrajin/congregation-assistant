package za.org.congregationassistant.data

import android.app.KeyguardManager
import android.content.Context
import za.org.congregationassistant.BuildConfig

internal enum class AdminPairingBlockReason {
    ANDROID_VERSION,
    SCREEN_LOCK,
}

internal fun adminPairingBlockReason(
    mode: DeviceMode,
    sdkInt: Int,
    deviceSecure: Boolean,
): AdminPairingBlockReason? = when {
    mode != DeviceMode.ADMIN -> null
    sdkInt < BackgroundCredentialKeyPolicy.LEGACY_ADMIN_MIN_SDK ->
        AdminPairingBlockReason.ANDROID_VERSION
    !deviceSecure -> AdminPairingBlockReason.SCREEN_LOCK
    else -> null
}

internal fun adminSessionRequiresSecureDevice(
    mode: DeviceMode,
    deviceSecure: Boolean,
): Boolean = mode == DeviceMode.ADMIN && !deviceSecure

internal interface DeviceSecurityPolicy {
    fun isDeviceSecure(): Boolean
}

internal class AndroidDeviceSecurityPolicy(context: Context) : DeviceSecurityPolicy {
    private val keyguardManager = context.getSystemService(KeyguardManager::class.java)

    override fun isDeviceSecure(): Boolean = keyguardManager?.isDeviceSecure == true
}

/**
 * The screen lock check the app's view model uses: Android's own, except in instrumented tests,
 * which may stand in a fixed answer so a group leader's reports can be tested with and without
 * a screen lock on any emulator. Release builds refuse a stand-in, as [MobileApiProvider] does.
 */
internal object DeviceSecurityPolicyProvider {
    @Volatile
    private var instrumentationPolicy: DeviceSecurityPolicy? = null

    fun get(context: Context): DeviceSecurityPolicy =
        instrumentationPolicy ?: AndroidDeviceSecurityPolicy(context)

    internal fun installInstrumentationPolicy(policy: DeviceSecurityPolicy) {
        check(BuildConfig.DEBUG) { "Test screen lock checks are unavailable in release builds." }
        instrumentationPolicy = policy
    }

    internal fun clearInstrumentationPolicy() {
        check(BuildConfig.DEBUG) { "Test screen lock checks are unavailable in release builds." }
        instrumentationPolicy = null
    }
}
