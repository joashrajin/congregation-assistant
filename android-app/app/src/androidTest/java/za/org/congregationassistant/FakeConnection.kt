package za.org.congregationassistant

import android.os.SystemClock
import androidx.test.platform.app.InstrumentationRegistry
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileRecoveryReason
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.MobileSessionOwnership
import za.org.congregationassistant.data.MobileSessionStore
import za.org.congregationassistant.data.MobileSigningKey
import za.org.congregationassistant.data.OwnedSessionClearResult
import za.org.congregationassistant.ui.AppViewModel

/*
 * A connection held in memory, for instrumented tests that run the real app against a
 * fake server: the session store and a signing key that signs anything.
 */

internal class FakeSessionStore(
    private var session: MobileSession?,
) : MobileSessionStore {
    private var ownerEpoch = 1L
    private var recoveryReason: MobileRecoveryReason? = null

    /** While set, the connection can't be read, as an administrator's can't while Android is locked. */
    @Volatile
    var locked = false

    override fun save(session: MobileSession) {
        ownerEpoch += 1
        this.session = session
    }

    override fun load(): MobileSession? {
        if (locked) throw CredentialDeviceLockedException()
        return session
    }

    override fun loadWithOwnership(): MobileSessionOwnership? {
        if (locked) throw CredentialDeviceLockedException()
        return session?.let { MobileSessionOwnership(it, ownerEpoch) }
    }

    override fun replaceIfOwned(ownership: MobileSessionOwnership, session: MobileSession): Boolean {
        if (ownership.epoch != ownerEpoch || ownership.session != this.session) return false
        this.session = session
        return true
    }

    override fun clear(deleteKey: Boolean) {
        ownerEpoch += 1
        session = null
    }

    override fun clearIfOwned(ownership: MobileSessionOwnership, deleteKey: Boolean): OwnedSessionClearResult {
        if (ownership.epoch != ownerEpoch || ownership.session != session) {
            return OwnedSessionClearResult(ownershipMatched = false)
        }
        clear(deleteKey)
        return OwnedSessionClearResult(ownershipMatched = true)
    }

    override fun recoveryRequiredReason(): MobileRecoveryReason? = recoveryReason

    override fun markRecoveryRequired(reason: MobileRecoveryReason): Boolean {
        recoveryReason = reason
        return true
    }

    override fun clearRecoveryRequired(reason: MobileRecoveryReason): Boolean {
        if (recoveryReason != reason) return false
        recoveryReason = null
        return true
    }

    override fun markRefreshStarted(ownership: MobileSessionOwnership): Boolean =
        ownership.epoch == ownerEpoch && ownership.session == session

    override fun cancelRefresh(ownership: MobileSessionOwnership): Boolean =
        ownership.epoch == ownerEpoch && session != null
}

internal object FakeSigningKey : MobileSigningKey {
    override fun publicKeyBase64(mode: DeviceMode): String = "unused"

    override fun sign(bytes: ByteArray, mode: DeviceMode): ByteArray = ByteArray(64) { bytes.size.toByte() }

    override fun backgroundCredentialAccessState(mode: DeviceMode): BackgroundCredentialAccessState =
        BackgroundCredentialAccessState.COMPATIBLE

    override fun reset() = Unit
}

/**
 * As the app opens, its view model reads the connection saved on the phone off the main thread.
 * A test that looks at the connection's state straight after building one waits for that first.
 */
internal fun AppViewModel.awaitConnectionRead(timeoutMillis: Long = 20_000L) {
    val deadline = SystemClock.uptimeMillis() + timeoutMillis
    while (true) {
        var reading = true
        InstrumentationRegistry.getInstrumentation().runOnMainSync { reading = state.connectionReading }
        if (!reading) return
        check(SystemClock.uptimeMillis() < deadline) { "Timed out waiting for the app to read its connection" }
        Thread.sleep(10)
    }
}
