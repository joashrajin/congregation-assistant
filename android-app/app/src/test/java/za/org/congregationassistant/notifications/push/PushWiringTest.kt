package za.org.congregationassistant.notifications.push

import java.nio.file.Files
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.findRepositoryFile

/** The parts of instant alerts that need Android to run, read from their source. */
class PushWiringTest {
    private fun source(path: String): String =
        Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/$path"))

    private fun String.body(start: String, end: String = "\n    }\n"): String {
        assertTrue(start, contains(start))
        return substringAfter(start).substringBefore(end)
    }

    private fun assertInOrder(text: String, vararg parts: String) {
        val found = parts.map { part -> text.indexOf(part).also { assertTrue(part, it >= 0) } }
        assertEquals(found.sorted(), found)
    }

    @Test
    fun `a sync that meets a locked phone is left as owed, not called done`() {
        val worker = source("notifications/push/PushSync.kt").substringAfter("internal class PushSyncWorker(")
        // Only reading the session finds the lock: asked before it, a new process sees none.
        assertInOrder(
            worker.body("private suspend fun sync(): Result {"),
            "val session = api.currentSession()",
            "if (api.isCredentialDeviceLocked()) return waitForUnlock()",
            "if (session == null) return Result.success()",
            "store.setSyncOwed(false)",
        )
        // Before Android 15 the lock shows only when the phone signs.
        assertTrue(worker.contains(Regex("""catch \(_: CredentialDeviceLockedException\) \{[^}]*waitForUnlock\(\)""")))
        val waiting = worker.body("private fun waitForUnlock(): Result {")
        assertInOrder(waiting, "setSyncOwed(true)", "UnlockCatchUp.arm(applicationContext)", "return Result.success()")

        // The unlock and both checks, once they run unlocked, ask for it.
        assertTrue(source("notifications/UnlockCatchUp.kt").body("fun run(context: Context) {").contains("PushSync.requestIfOwed(application)"))
        for (path in listOf("notifications/CongregationMessageNotifications.kt", "notifications/InboxNotifications.kt")) {
            val check = source(path).body("private suspend fun check(): CheckOutcome {")
            assertInOrder(
                check,
                "if (api.isCredentialDeviceLocked()) {",
                "PushSync.requestIfOwed(applicationContext)",
                "Version(session.server",
            )
        }
    }

    @Test
    fun `every return to the app asks whether the choices changed, without piling up`() {
        val resume = source("ui/AppViewModel.kt").body("fun onResume() {")
        assertInOrder(
            resume,
            "blockInsecureAdminAccess(session.mode) {",
            "PushSync.requestOnReturn(getApplication())",
            "shouldRefreshOnResume(",
        )
        val sync = source("notifications/push/PushSync.kt")
        assertTrue(sync.contains("fun requestOnReturn(context: Context) = request(context, ExistingWorkPolicy.KEEP)"))
        assertTrue(sync.contains("policy: ExistingWorkPolicy = ExistingWorkPolicy.APPEND_OR_REPLACE"))
        // A change made while a sync was sending is not lost with the return that KEEP ignored.
        val worker = sync.body("private suspend fun sync(): Result {")
        assertEquals(2, Regex("return askAgainIfChanged\\(store, session, enabled, choices\\)").findAll(worker).count())
        assertInOrder(sync.body("fun requestIfOwed(context: Context) {"), "isDeviceLocked) return", "takeSyncOwed()")
        assertTrue(sync.contains("remindersCanShow = coordinator.permissionState() == NotificationPermissionState.GRANTED"))
    }

    @Test
    fun `the receiver asks the site before a card goes first, signs nothing and passes on whether it alerted`() {
        val receiver = source("notifications/push/PushEventReceiver.kt")
        assertInOrder(
            receiver.body("private suspend fun receive("),
            "PushStore(context).listeningOn(channel) ?: return",
            "PushKind.fromPayload(",
        )
        assertInOrder(
            receiver.body("private suspend fun tell("),
            "val session = api.currentSession()",
            "credentialsLocked = api.isCredentialDeviceLocked()",
            "if (cardFirst && online && power.isInteractive && session != null && nothingNew(context, api, session, kind)) return",
            "check(cardFirst && PushNoticeCard(context, kind).post())",
        )
        val question = receiver.body("private suspend fun nothingNew(")
        assertEquals(
            listOf("messagesVersion", "inboxVersion"),
            Regex("""api\.(\w+)\(""").findAll(question).map { it.groupValues[1] }.toList(),
        )
        assertInOrder(question, "api.messagesVersion(session.server)", "CongregationMessageStore(context).lastVersion(")
        // A kind this phone may not show any more: WordPress is told, or it would go on sending.
        assertEquals(2, Regex("""\.canPost\(\)\) \{\s+return PushSync\.request\(context\)""").findAll(receiver).count())
        assertTrue(receiver.contains("if (reminders.permissionState() == NotificationPermissionState.GRANTED) reminders.refreshNow() else PushSync.request(context)"))
        assertTrue(question.contains("withTimeoutOrNull(VERSION_WAIT_MILLIS) { answer.await() } == true"))
        assertTrue(receiver.contains("private const val VERSION_WAIT_MILLIS = 5_000L"))

        val work = source("notifications/GroupedNotificationPublisher.kt")
        assertTrue(work.contains("workDataOf(FOR_PUSH_KEY to true, CARD_SHOWN_KEY to cardShown)"))
        assertTrue(work.contains("cardShown = input.getBoolean(CARD_SHOWN_KEY, false)"))
        for ((path, apply) in listOf(
            "notifications/CongregationMessageNotifications.kt" to "CongregationMessageInbox.apply(",
            "notifications/InboxNotifications.kt" to "InboxNotificationCoordinator.apply(",
        )) {
            val text = source(path)
            assertTrue(path, text.contains("quiet = source.quiet(card.shownSince(), newest"))
            assertTrue(path, text.body("private suspend fun check(): CheckOutcome {").substringAfter(apply).substringBefore("}").contains("source = source"))
        }
    }

    @Test
    fun `a tapped message notification reads the messages, after a read that began before the tap`() {
        val activity = source("MainActivity.kt")
        assertTrue(activity.contains("ParticipantNotificationDestination.MESSAGES -> appViewModel.openMessages(notificationAskedAt)"))
        assertTrue(activity.body("private fun takeNotificationDestination(").contains("notificationAskedAt = SystemClock.elapsedRealtime()"))

        val viewModel = source("ui/AppViewModel.kt")
        assertInOrder(
            viewModel.body("private fun readAskedMessages() {"),
            "if (!messagesReadNeeded(askedAt, messagesReadStartedAt)) {",
            "if (fullLoadsRunning > 0 || messagesReading) return",
            // Asked for on a locked phone, it is kept for the connection's first load.
            "val session = api.currentSession() ?: return\n        if (state.session?.deviceId != session.deviceId) return\n        messagesAskedAt = null",
            "readMessages(session.deviceId)",
        )
        // Both kinds of read that it may wait for come back to it.
        assertTrue(viewModel.body("private fun readMessages(").substringAfter("finally {").contains("readAskedMessages()"))
        assertTrue(viewModel.body("private suspend fun loadConnectedData(").substringAfter("finally {").contains("readAskedMessages()"))
        // Only a read that was answered counts, so a load whose messages failed is followed by one that says so.
        assertTrue(viewModel.contains("if (loadedMessages != null) messagesReadStartedAt = loadStartedAt"))
        assertTrue(viewModel.contains("if (messagesResult.isSuccess) messagesReadStartedAt = loadStartedAt"))
        assertTrue(viewModel.body("private fun readMessages(").contains("if (result.isSuccess) messagesReadStartedAt = startedAt"))
        // It opens the Notice board: the Overview has only the notices not opened yet.
        assertInOrder(
            viewModel.body("fun openMessages(askedAt: Long) {"),
            "messagesAskedAt = askedAt",
            "if (state.connectionReading) return",
            "openAskedNotices()",
            "readAskedMessages()",
        )
        assertTrue(
            viewModel.body("private fun openAskedNotices() {")
                .contains("if (messagesAskedAt != null && state.session != null) selectTab(state.noticesTab())"),
        )
        // There its notices come into view once the read has ended: they are under the form of a phone
        // that posts notices, or behind one that is open. Each tap asks once, and any other visit
        // asks for nothing.
        assertInOrder(
            viewModel.body("private fun openAskedNotices() {"),
            "selectTab(state.noticesTab())",
            "if (messagesAskedAt != null && state.tab == AppTab.MESSAGES) state = state.copy(tappedNotices = TappedNotices.READING)",
        )
        listOf("private fun readMessages(", "private suspend fun loadConnectedData(").forEach { read ->
            assertInOrder(viewModel.body(read).substringAfter("finally {"), "readAskedMessages()", "endAskedRead()")
        }
        assertTrue(
            viewModel.body("private fun endAskedRead() {")
                .contains("if (messagesAskedAt == null && !messagesReading && fullLoadsRunning == 0) state = state.withTappedNoticesRead()"),
        )
        assertTrue(viewModel.body("fun selectTab(tab: AppTab) {").contains("tappedNotices = if (opensAfresh) TappedNotices.NONE else state.tappedNotices,"))
        assertTrue(viewModel.body("fun tappedNoticesShown() {").contains("tappedNotices = TappedNotices.NONE"))
        val app = source("CongregationAssistantApp.kt")
        // On both boards: the one of a phone that posts, and the one of a phone that only reads.
        listOf("tappedNotices = state.tappedNotices,", "onTappedNoticesShown = viewModel::tappedNoticesShown,").forEach {
            assertEquals(it, 3, app.split(it).size)
        }
        // Also when the connection was still being read, or the phone was locked, as it was tapped.
        assertInOrder(viewModel.body("private fun openConnection(opening: ConnectionAtOpen) {"), "startRefresh(", "openAskedNotices()")
        assertInOrder(
            viewModel.body("fun onResume() {").substringAfter("if (firstLoadHere) {").substringBefore("val scopesChanged = "),
            "state = AppUiState(",
            "restoreSavedCopy(session)",
            "openAskedNotices()",
            "} else {",
        )
    }
}
