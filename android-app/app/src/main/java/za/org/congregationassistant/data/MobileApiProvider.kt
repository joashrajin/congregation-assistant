package za.org.congregationassistant.data

import android.content.Context
import za.org.congregationassistant.BuildConfig

/**
 * Owns the one process-wide mobile protocol client.
 *
 * Access and refresh credentials rotate together, and each refresh credential
 * may be used only once. Foreground UI and background reminder work must
 * therefore share the same client and refresh serialization boundary.
 */
internal object MobileApiProvider {
    @Volatile
    private var instance: MobileApiClient? = null
    @Volatile
    private var instrumentationInstance: MobileApiClient? = null

    fun get(context: Context): MobileApiClient =
        instrumentationInstance ?: instance ?: synchronized(this) {
            instrumentationInstance ?: instance ?: MobileApiClient(
                SecureSessionStore(context.applicationContext),
                DeviceKeyManager(context.applicationContext),
            ).also { instance = it }
        }

    /**
     * Instrumented owner tests must exercise the real Worker, coordinator, and
     * ViewModel against one shared rotating-credential client. Release builds
     * fail closed if any caller attempts to replace that process singleton.
     */
    internal fun installInstrumentationInstance(client: MobileApiClient) {
        check(BuildConfig.DEBUG) { "Test API clients are unavailable in release builds." }
        synchronized(this) {
            instrumentationInstance = client
        }
    }

    internal fun clearInstrumentationInstance() {
        check(BuildConfig.DEBUG) { "Test API clients are unavailable in release builds." }
        synchronized(this) {
            instrumentationInstance = null
        }
    }
}
