package za.org.congregationassistant.notifications.push

import android.app.BroadcastOptions
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build

/**
 * Asks the phone's Google Play services for a push address, through UnifiedPush's embedded
 * distributor: a small open-source library that talks to Play services directly, with no
 * Firebase or Google SDK in the app and no Firebase project behind it. The address only
 * works with the site's own key, so WordPress pushes to Google itself and nobody stands
 * in between. The library answers with broadcasts to [PushEventReceiver].
 */
internal object GooglePush {
    private const val ACTION_REGISTER = "org.unifiedpush.android.distributor.REGISTER"
    private const val ACTION_UNREGISTER = "org.unifiedpush.android.distributor.UNREGISTER"
    private const val EXTRA_TOKEN = "token"
    private const val EXTRA_VAPID = "vapid"
    private const val EXTRA_CALLER = "pi"
    private const val PLAY_SERVICES = "com.google.android.gms"

    /** Whether this phone has Google Play services, switched on. */
    fun available(context: Context): Boolean = try {
        context.packageManager.getApplicationInfo(PLAY_SERVICES, 0).enabled
    } catch (_: PackageManager.NameNotFoundException) {
        false
    }

    fun register(context: Context, channel: String, vapid: String) {
        send(context, Intent(ACTION_REGISTER).putExtra(EXTRA_TOKEN, channel).putExtra(EXTRA_VAPID, vapid))
    }

    fun unregister(context: Context, channel: String) {
        send(context, Intent(ACTION_UNREGISTER).putExtra(EXTRA_TOKEN, channel))
    }

    private fun send(context: Context, intent: Intent) {
        val application = context.applicationContext
        intent.setPackage(application.packageName)
            // How the library sees that the request is the app's own, before Android 14 and from it on.
            .putExtra(
                EXTRA_CALLER,
                PendingIntent.getBroadcast(
                    application,
                    0,
                    Intent().setPackage(application.packageName),
                    PendingIntent.FLAG_IMMUTABLE,
                ),
            )
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
            application.sendBroadcast(
                intent,
                null,
                BroadcastOptions.makeBasic().setShareIdentityEnabled(true).toBundle(),
            )
        } else {
            application.sendBroadcast(intent)
        }
    }
}
