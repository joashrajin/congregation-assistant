package za.org.congregationassistant.ui

import android.annotation.SuppressLint
import android.content.Context

/**
 * Whether this phone keeps a saved copy of its schedule and Overview for
 * weak or no connections. On unless turned off in Settings; it belongs to the
 * phone, so it stays when the phone is paired again.
 */
// commit(), like the other stores, so a failed save can be reported.
@SuppressLint("ApplySharedPref", "UseKtx")
internal class OfflineCopyPreferenceStore(context: Context) {
    private val preferences = context.applicationContext.getSharedPreferences(
        PREFERENCES,
        Context.MODE_PRIVATE,
    )

    fun keepCopy(): Boolean = preferences.getBoolean(KEEP_COPY, true)

    fun setKeepCopy(keep: Boolean): Boolean = preferences.edit().putBoolean(KEEP_COPY, keep).commit()

    private companion object {
        const val PREFERENCES = "offline_copy"
        const val KEEP_COPY = "keep_copy"
    }
}

/** What Settings shows under Storage on this phone. */
data class StorageUiState(
    val keepOfflineCopy: Boolean = true,
    val savedCopyBytes: Long = 0,
    val mapsBytes: Long = 0,
)
