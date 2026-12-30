package za.org.congregationassistant.notifications.push

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.SecureSessionStoreCacheTest.InMemorySharedPreferences

class PushStoreTest {
    private val store = PushStore(InMemorySharedPreferences())
    private val endpoint = "https://fcm.googleapis.com/fcm/send/eExampleInstance:APA91bExampleAddress_-01"

    private fun channel() = store.startChannel("device-1", "site-key", WebPushKeys("private", "public", "auth"))

    @Test
    fun `a push is heard only on the phone's own channel and with the switch on`() {
        val channel = channel()
        assertTrue(store.saveEndpoint(channel, endpoint))
        assertEquals(endpoint, store.listeningOn(channel)?.endpoint)
        assertNull("A channel this phone has left", store.listeningOn("another-channel"))

        // Switched off while WordPress has not heard of it yet: it goes on pushing.
        assertTrue(store.setEnabled(false))
        assertNull(store.listeningOn(channel))
        assertEquals("Kept until WordPress has dropped the address", channel, store.registration()?.channel)
        assertTrue(store.setEnabled(true))
        assertEquals(channel, store.listeningOn(channel)?.channel)

        assertTrue(store.clear())
        assertNull(store.listeningOn(channel))
    }

    @Test
    fun `a sync that met the lock is made up for once, and forgotten with the connection`() {
        assertFalse(store.takeSyncOwed())
        assertTrue(store.setSyncOwed(true))
        assertTrue(store.setSyncOwed(true))
        // The unlock, the message check and the inbox check may all ask: one sync.
        assertEquals(listOf(true, false, false), List(3) { store.takeSyncOwed() })

        // The sync meets the lock again, and an unlocked one takes the mark off itself.
        assertTrue(store.setSyncOwed(true))
        assertTrue(store.setSyncOwed(false))
        assertFalse(store.takeSyncOwed())

        assertTrue(store.setSyncOwed(true))
        assertTrue(store.setEnabled(false))
        assertTrue(store.clear())
        assertFalse(store.takeSyncOwed())
        assertFalse("The person's choice outlives the connection", store.enabled())
    }
}
