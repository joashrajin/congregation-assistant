package za.org.congregationassistant.ui

import java.nio.file.Files
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.InboxFeed
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.notifications.InboxFeedOrder

class InboxFeedOrderTest {
    private val source: String by lazy {
        Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt",
            ),
        )
    }

    private val notifications: String by lazy {
        Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/InboxNotifications.kt",
            ),
        )
    }

    @Test
    fun aSlowLoadAnswerDoesNotOverwriteAMarkReadThatStartedLater() {
        val order = InboxFeedOrder()
        val load = order.ticket()
        val markRead = order.ticket()

        assertTrue(order.accept(markRead))
        assertTrue(order.isNewest(markRead))
        // The load's older feed, with the item still unread, arrives last.
        assertFalse(order.accept(load))
        assertTrue(order.isNewest(markRead))
    }

    @Test
    fun answersInTheOrderTheyWereAskedForAreAllShown() {
        val order = InboxFeedOrder()
        val load = order.ticket()
        val refresh = order.ticket()

        assertTrue(order.accept(load))
        assertTrue(order.accept(refresh))
        // A request that failed leaves the order as it was.
        order.ticket()
        val later = order.ticket()
        assertTrue(order.accept(later))
    }

    @Test
    fun anAnswerOvertakenWhileItsNotificationsWereAppliedIsNotShown() {
        val order = InboxFeedOrder()
        val first = order.ticket()
        val second = order.ticket()

        assertTrue(order.accept(first))
        assertTrue(order.accept(second))
        assertFalse(order.isNewest(first))
    }

    @Test
    fun aReadThatOverlappedMarkingReadNeverOverwritesItsAnswer() {
        // The read starts while POST /inbox/X/read is on its way, and WordPress serves it
        // before the mark is saved, so it still has X unread.
        val arrivesFirst = InboxFeedOrder()
        val read = arrivesFirst.ticket()
        assertTrue(arrivesFirst.accept(read))
        // Marking read is stamped once answered, so its answer still wins.
        val markRead = arrivesFirst.ticket()
        assertTrue(arrivesFirst.accept(markRead))
        assertTrue(arrivesFirst.isNewest(markRead))

        val arrivesLast = InboxFeedOrder()
        val slowRead = arrivesLast.ticket()
        val answered = arrivesLast.ticket()
        assertTrue(arrivesLast.accept(answered))
        assertFalse(arrivesLast.accept(slowRead))

        listOf(
            "fun markInboxItemRead(" to "api.markInboxRead(notificationId)",
            "fun markAllInboxRead(" to "api.markAllInboxRead()",
        ).forEach { (function, request) ->
            val body = source.substringAfter(function).substringBefore("\n    }\n")
            assertTrue(function, body.indexOf(request) in 0 until body.indexOf("val ticket = inboxFeedOrder.ticket()"))
        }
    }

    @Test
    fun theAppAndTheBackgroundCheckApplyInOneOrder() {
        // A full load asks for the inbox early but applies it only once every request is
        // answered; the background check meanwhile fetched, notified Y and recorded V2.
        val order = InboxFeedOrder()
        val foregroundLoad = order.ticket()
        val backgroundCheck = order.ticket()
        assertTrue(order.accept(backgroundCheck))
        // The load's older feed, without Y, would cancel Y's notification: it is dropped.
        assertFalse(order.accept(foregroundLoad))

        assertTrue(source.contains("private val inboxFeedOrder = InboxFeedOrder.shared\n"))
        val worker = notifications.substringAfter("private suspend fun check(): Result {").substringBefore("private fun forgetIfConnectionIsGone")
        val stamp = worker.indexOf("val stamp = InboxFeedOrder.shared.ticket()")
        assertTrue(stamp in 0 until worker.indexOf("api.inbox()"))
        assertTrue(worker.contains(Regex("""InboxNotificationCoordinator\.apply\([^)]*stamp = stamp,""")))
        // Checked and applied under the one lock, so the two cannot interleave.
        val apply = notifications.substringAfter("internal object InboxNotificationCoordinator {").substringBefore("fun clear(")
        assertTrue(apply.contains("order = InboxFeedOrder.shared,"))
        assertTrue(apply.contains("synchronized(InboxNotificationStore.lock) {\n            if (!order.accept(stamp, deviceId, feed)) return false"))
    }

    @Test
    fun aDroppedAnswerShowsTheFeedThatOvertookIt() {
        // The load's answer loses to the background check's V2: the screen shows V2, as
        // the phone recorded it, not the feed it showed before the load (or nothing).
        val order = InboxFeedOrder()
        val v1 = InboxFeed(items = emptyList(), unreadCount = 1, version = "v1")
        val v2 = InboxFeed(items = emptyList(), unreadCount = 2, version = "v2")
        val foregroundLoad = order.ticket()
        val backgroundCheck = order.ticket()
        assertTrue(order.accept(backgroundCheck, "device-1", v2))
        assertFalse(order.accept(foregroundLoad, "device-1", v1))
        assertEquals(v2, order.newestFeed("device-1"))
        // Never another connection's feed, and none once the phone is disconnected.
        assertNull(order.newestFeed("device-2"))
        order.forgetFeed()
        assertNull(order.newestFeed("device-1"))

        val show = source.substringAfter("private suspend fun showInbox(").substringBefore("private suspend fun messagesIfChanged(")
        assertFalse(show.contains("if (!applied) return"))
        assertTrue(
            show.contains(
                "val shown = if (applied && inboxFeedOrder.isNewest(ticket)) feed else inboxFeedOrder.newestFeed(deviceId)\n" +
                    "        if (shown != null) state = state.copy(inbox = shown)",
            ),
        )
        val clear = notifications.substringAfter("internal object InboxNotificationCoordinator {").substringAfter("fun clear(")
        assertTrue(clear.substringBefore("\n    }\n").contains("InboxFeedOrder.shared.forgetFeed()"))
    }

    @Test
    fun everyInboxRequestTakesATicketAndShowInboxChecksIt() {
        val show = source.substringAfter("private suspend fun showInbox(").substringBefore("private suspend fun messagesIfChanged(")
        assertTrue(show.contains("InboxNotificationCoordinator.apply(app, deviceId, feed, notify = false, stamp = ticket)"))
        assertTrue(show.contains("if (state.session?.deviceId != deviceId) return\n        val shown = "))
        // Two loads, refresh, mark one read, mark all read.
        assertEquals(5, Regex("""inboxFeedOrder\.ticket\(\)""").findAll(source).count())
        val loadTickets = Regex("""val inboxTicket = inboxFeedOrder\.ticket\(\)\s+val inboxRequest = """).findAll(source).count()
        assertEquals(2, loadTickets)
    }

    @Test
    fun openingAnInboxItemGoesThroughSelectTab() {
        val open = source.substringAfter("fun markInboxNotificationRead(").substringBefore("fun markAllInboxRead(")
        assertTrue(open.contains("selectTab(destinationTab)"))
        assertFalse(open.contains("tab = destinationTab"))
        assertTrue(open.indexOf("selectTab(destinationTab)") in 0 until open.indexOf("if (!alreadyRead) markInboxItemRead("))
        // selectTab loads the phone's own report when Field service opens without it.
        val select = source.substringAfter("fun selectTab(tab: AppTab) {").substringBefore("fun receiveConnectLink(")
        assertTrue(select.contains("if (tab == AppTab.FIELD_SERVICE && state.selfReports == null) loadSelfReports()"))
        assertTrue(select.contains("inboxOpen = false,"))
    }
}
