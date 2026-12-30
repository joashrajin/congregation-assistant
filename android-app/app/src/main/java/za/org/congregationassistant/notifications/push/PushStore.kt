package za.org.congregationassistant.notifications.push

import android.annotation.SuppressLint
import android.content.Context
import android.content.SharedPreferences
import java.util.UUID

/**
 * What this phone keeps for push: one channel with its keys, the address Google gave it,
 * and what WordPress last accepted. Bound to one connection, like the other notification
 * stores; only the person's on/off choice outlives it.
 */
@SuppressLint("UseKtx")
internal class PushStore(private val preferences: SharedPreferences) {
    constructor(context: Context) : this(
        context.applicationContext.getSharedPreferences(PREFERENCES_NAME, Context.MODE_PRIVATE),
    )

    fun enabled(): Boolean = preferences.getBoolean(ENABLED, true)

    fun setEnabled(enabled: Boolean): Boolean = preferences.edit().putBoolean(ENABLED, enabled).commit()

    /**
     * The registration a push on [channel] is for; null when the person has switched instant
     * alerts off, also while WordPress has not heard of that yet, or the phone has left the channel.
     */
    fun listeningOn(channel: String): PushRegistration? =
        if (enabled()) registration()?.takeIf { it.channel == channel } else null

    fun registration(): PushRegistration? {
        val deviceId = preferences.getString(DEVICE_ID, null) ?: return null
        val channel = preferences.getString(CHANNEL, null) ?: return null
        val vapid = preferences.getString(VAPID, null) ?: return null
        val keys = WebPushKeys(
            privateKey = preferences.getString(PRIVATE_KEY, null) ?: return null,
            publicKey = preferences.getString(PUBLIC_KEY, null) ?: return null,
            auth = preferences.getString(AUTH, null) ?: return null,
        )
        return PushRegistration(
            deviceId = deviceId,
            channel = channel,
            vapid = vapid,
            keys = keys,
            endpoint = preferences.getString(ENDPOINT, null),
            accepted = preferences.getString(ACCEPTED, null),
            checkedAt = preferences.getLong(CHECKED_AT, 0L),
        )
    }

    /**
     * A new channel. Its name is always fresh: once a channel was given up, Google keeps
     * answering with an address that no longer works for the same name.
     */
    fun startChannel(deviceId: String, vapid: String, keys: WebPushKeys): String {
        val channel = UUID.randomUUID().toString()
        synchronized(lock) {
            forgetRegistration(preferences.edit())
                .putString(DEVICE_ID, deviceId)
                .putString(CHANNEL, channel)
                .putString(VAPID, vapid)
                .putString(PRIVATE_KEY, keys.privateKey)
                .putString(PUBLIC_KEY, keys.publicKey)
                .putString(AUTH, keys.auth)
                .commit()
        }
        return channel
    }

    /** Saves the address Google gave [channel]; false for a channel this phone has left. */
    fun saveEndpoint(channel: String, endpoint: String): Boolean = synchronized(lock) {
        preferences.getString(CHANNEL, null) == channel &&
            preferences.edit().putString(ENDPOINT, endpoint).commit()
    }

    /** WordPress has [accepted] this registration, as of [now]; false for a channel this phone has left. */
    fun recordAccepted(channel: String, accepted: String, now: Long): Boolean = synchronized(lock) {
        preferences.getString(CHANNEL, null) == channel &&
            preferences.edit().putString(ACCEPTED, accepted).putLong(CHECKED_AT, now).commit()
    }

    /** A sync met a locked administrator phone and did nothing; the next unlocked check makes up for it. */
    fun setSyncOwed(owed: Boolean): Boolean = synchronized(lock) {
        if (preferences.getBoolean(SYNC_OWED, false) == owed) return true
        val editor = preferences.edit()
        if (owed) editor.putBoolean(SYNC_OWED, true) else editor.remove(SYNC_OWED)
        editor.commit()
    }

    /** Takes the mark off, so that two callers ask for one sync; false when none is owed. */
    fun takeSyncOwed(): Boolean = synchronized(lock) {
        preferences.getBoolean(SYNC_OWED, false) && setSyncOwed(false)
    }

    /** Forgets the connection's channel; the person's choice stays. */
    fun clear(): Boolean = synchronized(lock) { forgetRegistration(preferences.edit()).commit() }

    private fun forgetRegistration(editor: SharedPreferences.Editor): SharedPreferences.Editor =
        listOf(DEVICE_ID, CHANNEL, VAPID, PRIVATE_KEY, PUBLIC_KEY, AUTH, ENDPOINT, ACCEPTED, CHECKED_AT, SYNC_OWED)
            .fold(editor) { current, key -> current.remove(key) }

    private companion object {
        val lock = Any()
        const val PREFERENCES_NAME = "push_registration_v1"
        const val ENABLED = "enabled"
        const val DEVICE_ID = "device_id"
        const val CHANNEL = "channel"
        const val VAPID = "vapid"
        const val PRIVATE_KEY = "private_key"
        const val PUBLIC_KEY = "public_key"
        const val AUTH = "auth"
        const val ENDPOINT = "endpoint"
        const val ACCEPTED = "accepted"
        const val CHECKED_AT = "checked_at"
        const val SYNC_OWED = "sync_owed"
    }
}

internal data class PushRegistration(
    val deviceId: String,
    val channel: String,
    val vapid: String,
    val keys: WebPushKeys,
    val endpoint: String?,
    /** [pushFingerprint] of what WordPress last accepted. */
    val accepted: String?,
    val checkedAt: Long,
)
