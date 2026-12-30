package za.org.congregationassistant.data

import android.os.Build
import android.security.KeyStoreException
import android.security.keystore.UserNotAuthenticatedException
import androidx.annotation.RequiresApi

/**
 * An administrator key is deliberately unavailable while Android is locked.
 * This is a temporary access state, not evidence that either credential key or
 * its encrypted session is corrupt.
 */
internal class CredentialDeviceLockedException(
    cause: Throwable? = null,
) : Exception("Unlock this phone to use WordPress-account access.", cause)

internal fun Throwable.isCredentialDeviceLockedFailure(): Boolean {
    var candidate: Throwable? = this
    repeat(MAX_CAUSE_DEPTH) {
        val current = candidate ?: return false
        if (current is UserNotAuthenticatedException) return true
        if (
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            requiresUserAuthentication(current)
        ) {
            return true
        }
        val next = current.cause
        if (next == null || next === current) return false
        candidate = next
    }
    return false
}

@RequiresApi(Build.VERSION_CODES.TIRAMISU)
private fun requiresUserAuthentication(error: Throwable): Boolean =
    error is KeyStoreException &&
        runCatching { error.requiresUserAuthentication() }.getOrDefault(false)

private const val MAX_CAUSE_DEPTH = 12
