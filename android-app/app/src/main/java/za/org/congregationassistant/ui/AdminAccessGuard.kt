package za.org.congregationassistant.ui

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.DeviceMode

/**
 * Stops an administrator phone that may not show its data. Used on the main thread.
 *
 * [message] says why it may not, or null when it may, without waiting: it goes by what the key
 * store last answered. Android's key store can fail for a moment, so when that answer is not the
 * good one the key store is asked again ([ask]), off the main thread, before anything is cleared.
 * Until it answers nothing goes on, and [hidesScreens] keeps what is loaded out of sight.
 */
internal class AdminAccessGuard(
    private val scope: CoroutineScope,
    private val message: (DeviceMode?) -> String?,
    private val ask: () -> BackgroundCredentialAccessState,
    /** The connection on the screens. If it goes or changes meanwhile, the answer is not about it. */
    private val connection: () -> String?,
    /** Empties the screens and shows the message. */
    private val clear: (String) -> Unit,
    /** The keys are good after all, and what had to stop has been started again. */
    private val onGoodAfterAll: () -> Unit,
    private val keyStoreDispatcher: CoroutineDispatcher = Dispatchers.IO,
) {
    private var asks by mutableIntStateOf(0)

    /** The screens were emptied, and no check has let anything load since. */
    private var emptied by mutableStateOf(false)
    private var recheck: Job? = null
    private val stopped = mutableListOf<() -> Unit>()

    /**
     * The key store is being asked again, so it is not known whether what is loaded may be shown.
     * Emptied screens have nothing to hide: Settings stays usable there, to disconnect the phone.
     */
    val hidesScreens: Boolean get() = asks > 0 && !emptied

    /**
     * Whether the caller must stop. [startAgain] runs once the key store says the keys are good
     * after all; by default the person taps again.
     */
    fun blocks(mode: DeviceMode?, startAgain: () -> Unit = {}): Boolean {
        val reason = reasonKnown(mode) ?: return false
        if (reason != ADMIN_CREDENTIAL_REPAIR_MESSAGE) {
            empty(reason)
            return true
        }
        stopped += startAgain
        if (recheck?.isActive != true) {
            recheck = scope.launch {
                val blocked = blocksOnceAsked(mode)
                val again = stopped.toList()
                stopped.clear()
                recheck = null
                // Not good once more, as another check failed meanwhile: the next tap asks again.
                if (blocked || reasonKnown(mode) != null) return@launch
                again.forEach { it() }
                onGoodAfterAll()
            }
        }
        return true
    }

    /** [blocks] for a coroutine: it waits for the key store's answer, so the caller goes on when the keys are good. */
    suspend fun blocksOnceAsked(mode: DeviceMode?): Boolean {
        if (reasonKnown(mode) == null) return false
        // Not in the caller's own coroutine: hiding the screens ends one that a screen started,
        // and the answer must still be acted on.
        return scope.async {
            val asked = connection()
            val reason = reasonOnceAsked(mode)
            when {
                connection() != asked -> true
                reason == null -> false
                else -> {
                    empty(reason)
                    true
                }
            }
        }.await()
    }

    /** As [message], but the keys need a new pairing only when the key store says so again. */
    suspend fun reasonOnceAsked(mode: DeviceMode?): String? {
        val reason = reasonKnown(mode)
        if (reason != ADMIN_CREDENTIAL_REPAIR_MESSAGE) return reason
        asks += 1
        return try {
            reason.takeUnless { withContext(keyStoreDispatcher) { ask() } == BackgroundCredentialAccessState.COMPATIBLE }
        } finally {
            asks -= 1
        }
    }

    private fun reasonKnown(mode: DeviceMode?): String? =
        message(mode).also { if (it == null) emptied = false }

    private fun empty(reason: String) {
        emptied = true
        clear(reason)
    }
}
