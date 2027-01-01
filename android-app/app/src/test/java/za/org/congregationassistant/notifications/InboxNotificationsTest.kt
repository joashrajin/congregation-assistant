package za.org.congregationassistant.notifications

import android.app.Notification
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import java.nio.file.Files
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.InboxFeed
import za.org.congregationassistant.data.InboxNotification
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.SecureSessionStoreCacheTest
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.EMERGENCY_INFO_REQUEST_INBOX_KIND
import za.org.congregationassistant.ui.NOTICE_PROPOSAL_INBOX_KIND
import za.org.congregationassistant.ui.PUBLISHER_REQUEST_INBOX_KIND
import za.org.congregationassistant.ui.TERRITORY_REQUEST_INBOX_KIND
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.inboxDestinationTab
import za.org.congregationassistant.ui.isRequestInboxKind
import za.org.congregationassistant.ui.screens.INBOX_NOTIFICATION_EXPLANATION
import za.org.congregationassistant.ui.screens.INBOX_NOTIFICATION_INFO
import za.org.congregationassistant.ui.screens.MONTHLY_REPORT_REMINDER_EXPLANATION
import za.org.congregationassistant.ui.screens.inboxCategoryLabel
import za.org.congregationassistant.ui.tellsOfRequests

class InboxNotificationsTest {
    private val fixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-inbox-v1.json")),
    )

    @Test
    fun parsesSharedInboxContractFixture() {
        val feed = JsonCodec.inboxFeed(fixture.getJSONObject("inbox").toString())
        val version = JsonCodec.inboxVersion(fixture.getJSONObject("versionResponse").toString())

        assertEquals(3, feed.unreadCount)
        assertEquals(4, feed.items.size)
        assertEquals("report_submitted", feed.items[0].kind)
        assertEquals("field_service_report", feed.items[0].category)
        assertEquals("field_service", feed.items[0].targetTab)
        assertEquals("assignments", feed.items[1].targetTab)
        assertEquals("2026-12-10", feed.items[1].occurrenceDate)
        assertEquals(feed.version, version)
        assertEquals(64, feed.versionToken?.length)
    }

    @Test
    fun rejectsMalformedInboxResponses() {
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxFeed("""{"items": [], "unreadCount": -1, "version": "0123456789abcdef"}""")
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxVersion("""{"version": "not-hex"}""")
        }
    }

    private fun inboxItem(
        id: String,
        kind: String = "\"assignment_assigned\"",
        category: String = "\"midweek_part\"",
        targetTab: String = "\"assignments\"",
        body: String = "\"Bible Reading on Thu 10 Dec 2026.\"",
    ) = """{"id": "$id", "kind": $kind, "category": $category, "title": "New assignment", """ +
        """"body": $body, "targetTab": $targetTab, "createdAt": "2026-12-01T09:00:00Z", "readAt": null}"""

    private fun inbox(vararg items: String) =
        """{"items": [${items.joinToString(",")}], "unreadCount": ${items.size}, "version": "${"a".repeat(32)}"}"""

    @Test
    fun newerServerValuesAreShownGenericallyAndOneBadItemIsLeftOut() {
        val feed = JsonCodec.inboxFeed(
            inbox(
                inboxItem("known", targetTab = "\"field_service\""),
                inboxItem("new-kind", kind = "\"hall_duty_assigned\"", category = "\"hall_duty\""),
                inboxItem("no-tab", targetTab = "null"),
                inboxItem("new-tab", targetTab = "\"territories\""),
                inboxItem("missing-tab").replace(""", "targetTab": "assignments"""", ""),
                inboxItem("bad-kind", kind = "\"Assignment Assigned\""),
                inboxItem("long-kind", kind = "\"${"a".repeat(33)}\""),
                inboxItem("bad-category", category = "7"),
                inboxItem("long-body", body = "\"${"x".repeat(501)}\""),
                "\"not an object\"",
                "null",
            ),
        )

        assertEquals(listOf("known", "new-kind", "no-tab", "new-tab", "missing-tab"), feed.items.map { it.id })
        assertEquals(listOf("field_service", "assignments", "assignments", "assignments", "assignments"), feed.items.map { it.targetTab })
        assertEquals("hall_duty_assigned", feed.items[1].kind)
        assertEquals("hall_duty", feed.items[1].category)
        assertEquals("Update", inboxCategoryLabel(feed.items[1].category))
        assertEquals(11, feed.unreadCount)
    }

    @Test
    fun theEnvelopeIsStillCheckedWhole() {
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxFeed("""{"unreadCount": 0, "version": "${"a".repeat(32)}"}""")
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxFeed(inbox(*Array(201) { inboxItem("n-$it") }))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxFeed(inbox(inboxItem("same"), inboxItem("same")))
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxFeed(inbox(inboxItem("n-1")).replace("\"version\": \"", "\"version\": \"X"))
        }
    }

    @Test
    fun inboxNotificationsAreSecretOnTheLockScreenLikeReminderCards() {
        assertEquals(Notification.VISIBILITY_SECRET, InboxNotificationPublisher.CHANNEL_LOCKSCREEN_VISIBILITY)
        assertEquals(NotificationCompat.VISIBILITY_SECRET, InboxNotificationPublisher.NOTIFICATION_VISIBILITY)
        assertEquals(
            InboxNotificationPublisher.CHANNEL_LOCKSCREEN_VISIBILITY,
            InboxNotificationPublisher.CONFIG.channelLockscreenVisibility,
        )
        assertEquals(
            InboxNotificationPublisher.NOTIFICATION_VISIBILITY,
            InboxNotificationPublisher.CONFIG.notificationVisibility,
        )
        val inboxSource = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/InboxNotifications.kt",
            ),
        )
        assertFalse(inboxSource.contains("VISIBILITY_PRIVATE"))
        assertTrue(inboxSource.contains("channelLockscreenVisibility = CHANNEL_LOCKSCREEN_VISIBILITY"))
        assertTrue(inboxSource.contains("notificationVisibility = NOTIFICATION_VISIBILITY"))

        val groupedSource = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/GroupedNotificationPublisher.kt",
            ),
        )
        assertEquals(1, Regex("""lockscreenVisibility = config\.channelLockscreenVisibility""").findAll(groupedSource).count())
        // The item and the group summary.
        assertEquals(2, Regex("""\.setVisibility\(config\.notificationVisibility\)""").findAll(groupedSource).count())
    }

    @Test
    fun theWorkerSignsNothingUntilAForegroundLoadSavedTheCheckToken() {
        assertFalse(inboxWorkerMayFetch(cachedToken = null, cachedVersion = null))
        assertFalse(inboxWorkerMayFetch(cachedToken = "a".repeat(64), cachedVersion = null))
        assertFalse(inboxWorkerMayFetch(cachedToken = null, cachedVersion = "b".repeat(32)))
        assertTrue(inboxWorkerMayFetch(cachedToken = "a".repeat(64), cachedVersion = "b".repeat(32)))

        val source = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/InboxNotifications.kt",
            ),
        )
        val worker = source.substringAfter("private suspend fun check(): CheckOutcome {").substringBefore("private fun forgetIfConnectionIsGone")
        val gate = worker.indexOf("if (!inboxWorkerMayFetch(cachedToken, cachedVersion)) return CheckOutcome.COULD_NOT_READ")
        val unsignedCheck = worker.indexOf("api.inboxVersion(")
        val signedFetch = worker.indexOf("api.inbox()")
        assertTrue(gate >= 0)
        assertTrue(gate < unsignedCheck)
        assertTrue(unsignedCheck < signedFetch)
        assertEquals(1, Regex("""api\.inbox\(\)""").findAll(worker).count())
    }

    @Test
    fun anEmptyCheckAnswerTakesTheSignedPathInsteadOfForgettingThePhone() {
        // WordPress answers "" for an unknown, revoked or expired token, after a key
        // change, and when its database briefly fails.
        assertEquals("", JsonCodec.inboxVersion("""{"version": ""}"""))
        // A feed's own version is never empty.
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.inboxFeed("""{"items": [], "unreadCount": 0, "version": ""}""")
        }
        val token = "a".repeat(64)
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("", "b".repeat(32), token, lastEmptyTry = null, now = 1_000L))
        assertEquals(InboxWorkerStep.NOTHING_NEW, inboxWorkerStep("b".repeat(32), "b".repeat(32), token, lastEmptyTry = null, now = 1_000L))
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("c".repeat(32), "b".repeat(32), token, lastEmptyTry = null, now = 1_000L))

        val source = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/InboxNotifications.kt",
            ),
        )
        val worker = source.substringAfter("private suspend fun check(): CheckOutcome {").substringBefore("private fun forgetIfConnectionIsGone")
        // The unsigned answer alone never removes the notifications, the saved token or
        // the periodic check: only a signed answer (a 401 ends the session) does.
        val beforeSignedFetch = worker.substringBefore("api.inbox()")
        assertFalse(beforeSignedFetch.contains("InboxNotificationCoordinator.clear"))
        assertFalse(beforeSignedFetch.contains("InboxNotificationWorkScheduler.cancel"))
        assertTrue(worker.contains(Regex("""InboxNotificationCoordinator\.apply\([^)]*notify = true,""")))
        assertTrue(worker.substringAfter("catch (_: Exception) {").contains("forgetIfConnectionIsGone(api)"))
    }

    @Test
    fun aSecondEmptyAnswerForTheSameTokenMakesNoSignedCallFor12Hours() {
        val token = "a".repeat(64)
        val cached = "b".repeat(32)
        val signedAt = 1_800_000_000_000L
        val tried = InboxEmptyAnswerTry(token, signedAt)
        val minute = 60_000L

        // The first "" signs once; while the fault lasts, the next checks do not.
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("", cached, token, lastEmptyTry = null, now = signedAt))
        assertEquals(InboxWorkerStep.NOTHING_NEW, inboxWorkerStep("", cached, token, tried, now = signedAt + 15 * minute))
        assertEquals(
            InboxWorkerStep.NOTHING_NEW,
            inboxWorkerStep("", cached, token, tried, now = signedAt + INBOX_EMPTY_ANSWER_RETRY_MILLIS - 1),
        )
        // Tried again after 12 hours, for a new token, or if the clock went back.
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("", cached, token, tried, now = signedAt + INBOX_EMPTY_ANSWER_RETRY_MILLIS))
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("", cached, "c".repeat(64), tried, now = signedAt + 15 * minute))
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("", cached, token, tried, now = signedAt - minute))
        // A real version still decides as before.
        assertEquals(InboxWorkerStep.FETCH, inboxWorkerStep("c".repeat(32), cached, token, tried, now = signedAt + minute))
        assertEquals(INBOX_EMPTY_ANSWER_RETRY_MILLIS, 12L * 60 * 60 * 1000)

        val source = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/InboxNotifications.kt",
            ),
        )
        val worker = source.substringAfter("private suspend fun check(): CheckOutcome {").substringBefore("private fun forgetIfConnectionIsGone")
        // Remembered before signing, so a call that fails is not repeated either.
        val remember = worker.indexOf("store.recordEmptyAnswerTry(InboxEmptyAnswerTry(token, now))")
        assertTrue(remember in 0 until worker.indexOf("api.inbox()"))
        assertTrue(worker.contains("inboxWorkerStep(remoteVersion, cachedVersion, token, lastEmptyTry, now)"))
        // Any recorded feed (background or foreground) and a cleared connection forget it.
        val store = source.substringAfter("internal class InboxNotificationStore(").substringBefore("internal companion object")
        listOf("fun record(", "fun clear(").forEach { function ->
            val body = store.substringAfter(function).substringBefore(".commit()")
            assertTrue(function, body.contains(".remove(EMPTY_ANSWER_TOKEN)"))
            assertTrue(function, body.contains(".remove(EMPTY_ANSWER_AT)"))
        }
    }

    @Test
    fun theGroupSummaryIsCancelledOnlyOnceNoItemIsLeft() {
        // Cancelling a summary makes Android cancel the group's items with it.
        assertEquals(GroupSummaryAction.CANCEL, groupSummaryAction(summarised = 0, notListed = 0, summaryActive = true, canPost = true))
        assertEquals(GroupSummaryAction.CANCEL, groupSummaryAction(summarised = 0, notListed = 0, summaryActive = false, canPost = false))
        // Two of three read: the summary stays, listing the one still unread.
        assertEquals(GroupSummaryAction.POST, groupSummaryAction(summarised = 1, notListed = 0, summaryActive = true, canPost = true))
        assertEquals(GroupSummaryAction.LEAVE, groupSummaryAction(summarised = 1, notListed = 0, summaryActive = true, canPost = false))
        // One alone gets no summary.
        assertEquals(GroupSummaryAction.LEAVE, groupSummaryAction(summarised = 1, notListed = 0, summaryActive = false, canPost = true))
        assertEquals(GroupSummaryAction.POST, groupSummaryAction(summarised = 2, notListed = 0, summaryActive = false, canPost = true))
        assertEquals(GroupSummaryAction.LEAVE, groupSummaryAction(summarised = 2, notListed = 0, summaryActive = true, canPost = false))

        // GroupedNotificationPublisher enforces this, and both publishers delegate to it.
        val groupedSource = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/GroupedNotificationPublisher.kt",
            ),
        )
        val summary = groupedSource.substringAfter("fun publishSummary(").substringBefore("internal fun channel()")
        assertTrue(summary.contains("when (groupSummaryAction(summarised.size, notListed.size, summaryActive, canPost()))"))
        assertEquals(1, Regex("""cancel\(config\.summaryNotificationId\)""").findAll(summary).count())
        assertTrue(summary.contains("GroupSummaryAction.CANCEL -> notificationManager.cancel(config.summaryNotificationId)"))

        listOf("InboxNotifications.kt", "CongregationMessageNotifications.kt").forEach { file ->
            val source = Files.readString(
                MeetingsContractHarness.findRepositoryFile(
                    "android-app/app/src/main/java/za/org/congregationassistant/notifications/$file",
                ),
            )
            val publisherSummary = source.substringAfter("fun publishSummary(").substringBefore("internal fun channel()")
            assertTrue(file, publisherSummary.contains("delegate.publishSummary("))
        }
    }

    @Test
    fun readingOneNoticeOverTheSavedCopyKeepsTheNotificationsOfNoticesThatCopyLeavesOut() {
        // Two notices have a notification under a summary. The saved copy on screen has only the
        // first: the other is for the elders. The first is opened, which takes its notification away.
        val active = setOf("n-1", "n-2")
        val showing = emptyList<CongregationMessage>()
        val summarised = congregationMessageSummaryMessages(showing, active, posted = emptySet(), cancelled = setOf("n-1"))
        val listed = summarised.mapTo(mutableSetOf(), CongregationMessage::id)
        assertEquals(emptySet<String>(), listed)
        val notListed = notificationsNotListed(active, posted = emptySet(), cancelled = setOf("n-1"), listed = listed)
        assertEquals(setOf("n-2"), notListed)
        // Cancelling the summary would take the elders' notice away unread; it stays as it is.
        listOf(true, false).forEach { canPost ->
            assertEquals(
                GroupSummaryAction.LEAVE,
                groupSummaryAction(summarised = listed.size, notListed = notListed.size, summaryActive = true, canPost = canPost),
            )
        }

        // The one opened was the last: nothing is left for the summary to stand over.
        val last = notificationsNotListed(setOf("n-1"), posted = emptySet(), cancelled = setOf("n-1"), listed = emptySet())
        assertEquals(emptySet<String>(), last)
        assertEquals(GroupSummaryAction.CANCEL, groupSummaryAction(summarised = 0, notListed = last.size, summaryActive = true, canPost = true))
        // One the summary lists, or has just been posted into it, is no reason to leave it.
        assertEquals(emptySet<String>(), notificationsNotListed(setOf("n-1"), posted = setOf("n-2"), cancelled = emptySet(), listed = active))
        assertEquals(GroupSummaryAction.POST, groupSummaryAction(summarised = 1, notListed = 1, summaryActive = true, canPost = true))
    }

    @Test
    fun messageAndInboxPublishersKeepDistinctChannelsGroupsIdsDeepLinksAndVisibility() {
        val messages = CongregationMessagePublisher.CONFIG
        val inbox = InboxNotificationPublisher.CONFIG

        assertEquals(CongregationMessagePublisher.CHANNEL_ID, messages.channelId)
        assertEquals(InboxNotificationPublisher.CHANNEL_ID, inbox.channelId)
        assertNotEquals(messages.channelId, inbox.channelId)

        assertEquals(CongregationMessagePublisher.GROUP_KEY_MESSAGES, messages.groupKey)
        assertEquals(InboxNotificationPublisher.GROUP_KEY_INBOX, inbox.groupKey)
        assertNotEquals(messages.groupKey, inbox.groupKey)

        val notificationIds = setOf(
            messages.notificationId,
            messages.summaryNotificationId,
            inbox.notificationId,
            inbox.summaryNotificationId,
        )
        assertEquals(4, notificationIds.size)
        assertEquals(CongregationMessagePublisher.NOTIFICATION_ID, messages.notificationId)
        assertEquals(CongregationMessagePublisher.SUMMARY_NOTIFICATION_ID, messages.summaryNotificationId)
        assertEquals(InboxNotificationPublisher.NOTIFICATION_ID, inbox.notificationId)
        assertEquals(InboxNotificationPublisher.SUMMARY_NOTIFICATION_ID, inbox.summaryNotificationId)

        assertEquals(ParticipantNotificationDeepLink.MESSAGES_URI, messages.deepLinkUri)
        assertEquals(ParticipantNotificationDeepLink.INBOX_URI, inbox.deepLinkUri)
        assertNotEquals(messages.deepLinkUri, inbox.deepLinkUri)

        assertEquals(Notification.VISIBILITY_PRIVATE, messages.channelLockscreenVisibility)
        assertEquals(NotificationCompat.VISIBILITY_PRIVATE, messages.notificationVisibility)
        assertEquals(Notification.VISIBILITY_SECRET, inbox.channelLockscreenVisibility)
        assertEquals(NotificationCompat.VISIBILITY_SECRET, inbox.notificationVisibility)

        assertNotEquals(
            CongregationMessageWorkScheduler.UNIQUE_WORK_NAME,
            InboxNotificationWorkScheduler.UNIQUE_WORK_NAME,
        )
    }

    @Test
    fun deliveryNotifiesOnlyNewUnreadNotificationsAndCancelsReadOnes() {
        val unreadNew = InboxNotification(
            id = "n-1",
            kind = "assignment_assigned",
            category = "midweek_part",
            title = "New assignment",
            body = "Bible Reading on Thu 10 Dec 2026.",
            targetTab = "assignments",
            createdAt = "2026-12-01T09:00:00Z",
            readAt = null,
        )
        val unreadSeen = unreadNew.copy(id = "n-2")
        val nowRead = unreadNew.copy(id = "n-3", readAt = "2026-12-01T10:00:00Z")

        val background = inboxDelivery(
            items = listOf(unreadNew, unreadSeen, nowRead),
            seenIds = setOf("n-2", "n-3", "n-gone"),
            notify = true,
        )
        assertEquals(listOf("n-1"), background.notify.map { it.id })
        assertEquals(setOf("n-3", "n-gone"), background.cancelIds)
        assertEquals(setOf("n-1", "n-2", "n-3"), background.seenIds)

        val foreground = inboxDelivery(
            items = listOf(unreadNew),
            seenIds = emptySet(),
            notify = false,
        )
        assertEquals(emptyList<String>(), foreground.notify.map { it.id })
        assertEquals(setOf("n-1"), foreground.seenIds)
    }

    @Test
    fun parsesInboxNotificationDeepLinkAndRejectsTamperedLinks() {
        assertEquals(
            ParticipantNotificationDestination.INBOX,
            ParticipantNotificationDeepLink.parse(ParticipantNotificationDeepLink.INBOX_URI),
        )
        assertNull(ParticipantNotificationDeepLink.parse("${ParticipantNotificationDeepLink.INBOX_URI}?tab=1"))
    }

    @Test
    fun readsTheSharedInboxEdgeFixture() {
        val edge = JSONObject(
            Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-inbox-edge-v1.json")),
        )
        val feed = JsonCodec.inboxFeed(edge.getJSONObject("inbox").toString())
        val expected = edge.getJSONObject("expected")
        val ids = feed.items.map { it.id }
        val shown = expected.getJSONArray("alwaysShownIds")
        for (index in 0 until shown.length()) {
            assertTrue(shown.getString(index) in ids)
        }
        val known = (0 until shown.length()).map { shown.getString(it) } +
            expected.getJSONArray("mayBeSkippedIds").let { list -> (0 until list.length()).map { list.getString(it) } }
        assertTrue(ids.all { it in known })
        assertTrue(feed.items.all { it.targetTab == "assignments" || it.targetTab == "field_service" })
        val unknown = feed.items.single { it.id == "notif-kind-unknown" }
        assertEquals(expected.getString("fallbackCategoryLabel"), inboxCategoryLabel(unknown.category))
    }

    @Test
    fun noticesAboutWaitingRequestsOpenTheListWhereTheyAreAnswered() {
        val notices = fixture.getJSONObject("requestNotices")
        val feed = JsonCodec.inboxFeed(
            JSONObject(fixture.getJSONObject("inbox").toString())
                .put("items", notices.getJSONArray("items"))
                .put("unreadCount", notices.getInt("unreadCount"))
                .toString(),
        )
        assertEquals(listOf(PUBLISHER_REQUEST_INBOX_KIND, TERRITORY_REQUEST_INBOX_KIND), feed.items.map { it.kind })
        assertEquals(listOf("Midweek meeting", "Territory"), feed.items.map { inboxCategoryLabel(it.category) })
        val (part, card) = feed.items
        assertEquals("Ada Example can’t do Bible Reading (Student) on Thu 24 Jan 2030.", part.body)
        assertEquals("Group 1 asked for Territory 11 (Oak Ridge).", card.body)
        // They are told like any other update, and not again once seen.
        assertEquals(2, inboxDelivery(feed.items, seenIds = emptySet(), notify = true).notify.size)

        // Where each leads is tested in InboxRequestRouteTest. Until it is open or refused it counts as unread.
        assertTrue(feed.tellsOfRequests())
        assertFalse(feed.copy(items = feed.items.map { it.copy(readAt = it.createdAt) }).tellsOfRequests())
        assertFalse(JsonCodec.inboxFeed(fixture.getJSONObject("inbox").toString()).tellsOfRequests())
    }

    @Test
    fun noticesForApprovalAndTheirAnswersOpenTheNoticeBoard() {
        val contract = JSONObject(
            Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-notice-proposals-v1.json")),
        ).getJSONObject("inbox")
        val category = contract.getString("category")
        val kinds = contract.getJSONArray("kinds").let { list -> List(list.length(), list::getString) }
        val feed = JsonCodec.inboxFeed(inbox(*kinds.map { inboxItem(it, kind = "\"$it\"", category = "\"$category\"") }.toTypedArray()))
        assertEquals(kinds, feed.items.map { it.kind })
        assertEquals("Notice board", inboxCategoryLabel(category))

        val scopes = listOf("schedule:read", "assignments:self")
        val phones = listOf(
            // The Coordinator's, once the notices have loaded.
            availableTabs(scopes, canSendMessages = true, administrator = true),
            // An elder's, also before they have: the board itself then says that it is loading.
            availableTabs(scopes, canReadNotices = true),
        )
        phones.forEach { tabs ->
            kinds.forEach { kind -> assertEquals(kind, AppTab.MESSAGES, inboxDestinationTab("assignments", tabs, AppTab.SETTINGS, kind)) }
            assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("assignments", tabs, AppTab.SETTINGS, "assignment_assigned"))
        }
        // A site without notices, such as one with an older plugin by now.
        assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("assignments", availableTabs(scopes), AppTab.SETTINGS, kinds[0]))

        // One that waits goes from the Inbox once it is answered, so the Inbox is read again after an
        // answer. The answers themselves stay.
        assertEquals(NOTICE_PROPOSAL_INBOX_KIND, kinds[0])
        fun only(kind: String) = feed.copy(items = feed.items.filter { it.kind == kind })
        assertTrue(only(NOTICE_PROPOSAL_INBOX_KIND).tellsOfRequests())
        kinds.drop(1).forEach { assertFalse(it, only(it).tellsOfRequests()) }
    }

    @Test
    fun theRequestForEmergencyInfoLeadsToWhereTheFamilyAnswersIt() {
        val sent = JSONObject(
            Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-emergency-info-request-v1.json")),
        ).getJSONObject("inboxItem")
        val item = JSONObject(inboxItem("ask"))
        listOf("kind", "category", "title", "body", "targetTab").forEach { item.put(it, sent.getString(it)) }
        val read = JsonCodec.inboxFeed(inbox(item.toString())).items.single()
        assertEquals(EMERGENCY_INFO_REQUEST_INBOX_KIND, read.kind)
        assertEquals("Emergency", inboxCategoryLabel(read.category))
        // Told once, like any other update; its own notification leads to the Inbox, and its text is
        // as secret on a lock screen as theirs.
        assertEquals(listOf("ask"), inboxDelivery(listOf(read), seenIds = emptySet(), notify = true).notify.map { it.id })
        assertEquals(ParticipantNotificationDeepLink.INBOX_URI, inboxItemDeepLink(read))
        assertFalse(isRequestInboxKind(read.kind))

        // Once the family has answered, WordPress says it is read. So the app reads the Inbox again,
        // and the bell and the notification that shows go with that answer.
        val unread = JsonCodec.inboxFeed(inbox(item.toString()))
        val answered = unread.copy(items = listOf(read.copy(readAt = read.createdAt)), unreadCount = 0)
        assertTrue(unread.tellsOfRequests())
        assertFalse(answered.tellsOfRequests())
        val store = store()
        val posting = FakePosting()
        val order = InboxFeedOrder()
        fun apply(feed: InboxFeed, notify: Boolean) =
            assertTrue(InboxNotificationCoordinator.apply(store, posting, order, "device-1", feed, notify, order.ticket()))
        apply(unread.copy(items = emptyList(), unreadCount = 0), notify = true)
        apply(unread, notify = true)
        assertEquals(setOf("ask"), posting.showing.keys)
        // Also one the background check told of, which the app itself has not read yet.
        assertTrue(order.newestFeed("device-1").tellsOfRequests())
        apply(answered, notify = false)
        assertEquals(emptySet<String>(), posting.showing.keys)

        // On a publisher's phone and on an administrator's: the Overview, with the form over it.
        listOf(
            availableTabs(listOf("schedule:read", "assignments:self")),
            availableTabs(listOf("schedule:read", "assignments:self", "emergency:read"), administrator = true, canManageFamilies = true),
        ).forEach { tabs ->
            assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab(read.targetTab, tabs, AppTab.SETTINGS, read.kind))
        }
        val tap = source("ui/AppViewModel.kt").substringAfter("fun markInboxNotificationRead(").substringBefore("\n    }\n")
        assertTrue(tap.contains("if (kind == EMERGENCY_INFO_REQUEST_INBOX_KIND && state.tab == AppTab.ASSIGNMENTS) {\n            openSelfEmergencyInfo()"))
    }

    @Test
    fun aNoticeAboutARequestWaitsForWordPressAndIsMarkedReadOnceItHasOpened() {
        val viewModel = source("ui/AppViewModel.kt")
        fun body(start: String) = viewModel.substringAfter(start).substringBefore("\n    }\n")
        assertTrue(body("fun markInboxNotificationRead(").contains("openInboxRequest(PendingInboxRequest(kind, notificationId, alreadyRead))"))
        // The end of every connected load takes it further, and leaving the Inbox ends it.
        assertTrue(body("private suspend fun loadConnectedData(").contains("continueInboxRequest()"))
        // A tap that finds no load to wait for starts one, and only a tap does: as a load ends, a
        // request it did not settle is given up, not loaded for again (InboxRequestRouteTest).
        val started = body("private fun openInboxRequest(").substringAfter("InboxRequestRoute.LOAD -> {").substringBefore("InboxRequestRoute.NOT_HERE ->")
        assertTrue(started.indexOf("state.withPendingInboxRequest(request)") in 0 until started.indexOf("refresh()"))
        // While Attendance or Messages is being read no load starts, so the tap says so: never nothing.
        assertTrue(started.substringAfter("if (state.loading) {").substringBefore("return").contains("requestUnknown()"))
        assertTrue(body("private fun continueInboxRequest(").contains("if (fullLoadsRunning == 0) state.pendingInboxRequest?.let { openInboxRequest(it, afterLoad = true) }"))
        assertTrue(viewModel.substringAfter("fun selectTab(tab: AppTab)").substringBefore("if (blocked) return").contains("state.withoutPendingInboxRequest()"))
        assertTrue(body("fun closeInbox(").contains("state.withoutPendingInboxRequest()"))
        // A card open in Territories goes, with its download, before the requests show.
        val open = body("private fun openCardRequests(")
        assertTrue(open.contains("closeTerritoryCard()"))
        assertTrue(open.contains("state.withCardRequestsOpening()"))
        // Not while WordPress has not answered, nor when it could not be reached.
        assertFalse(body("private fun requestUnknown(").contains("markInboxItemRead"))
        assertTrue(body("private fun requestOpened(").contains("markInboxItemRead"))
        // A notice WordPress no longer has leaves the Inbox.
        assertTrue(body("private fun markInboxItemRead(").contains("status == 404"))
        // So does one this phone has answered, with its notification.
        assertTrue(body("fun markAssignmentNoticeHandled(").contains("rereadInboxWithRequests()"))
        assertTrue(body("private fun <T> territoryServantWrite(").contains("rereadInboxWithRequests()"))
        assertTrue(body("private fun emergencyInfoAnswered(").endsWith("rereadInboxWithRequests()"))
        assertEquals(2, Regex("rereadInboxWithRequests\\(\\)").findAll(body("private fun saveMaintenance(")).count())
        val again = body("private fun rereadInboxWithRequests(")
        assertTrue(again.contains("state.session?.deviceId?.let(inboxFeedOrder::newestFeed)"))
        assertTrue(again.contains("if (state.inbox.tellsOfRequests() || newest.tellsOfRequests()) refreshInbox()"))
        assertTrue(source("CongregationAssistantApp.kt").contains("cardRequests = state.cardRequests"))
        // Settings says these notices come with the rest.
        assertTrue(INBOX_NOTIFICATION_INFO.contains("If you answer requests, it also tells you when one arrives."))
    }

    /**
     * The view model cannot run in these tests (it needs Android itself), so the only
     * check on its wiring reads its text. Everything the notification classes do is
     * tested by running them.
     */
    private fun source(path: String): String =
        Files.readString(MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/$path"))

    @Test
    fun theFirstAnswerOfAConnectionOnlyRecordsWhatIsAlreadyThere() {
        // Whoever asks: without a recorded answer nothing notifies, so a phone that has
        // just connected is not sent every territory reminder and update that existed.
        assertFalse(inboxMayNotify(requested = true, hasBaseline = false, enabled = true, canPost = true))
        assertTrue(inboxMayNotify(requested = true, hasBaseline = true, enabled = true, canPost = true))
        // The app's own loads never notify, and the switch and Android still decide.
        assertFalse(inboxMayNotify(requested = false, hasBaseline = true, enabled = true, canPost = true))
        assertFalse(inboxMayNotify(requested = true, hasBaseline = true, enabled = false, canPost = true))
        assertFalse(inboxMayNotify(requested = true, hasBaseline = true, enabled = true, canPost = false))

        // What existed at the first answer is seen; only what comes later notifies.
        fun item(id: String) = JsonCodec.inboxFeed(inbox(inboxItem(id))).items.single()
        val existing = listOf(item("territory-90"), item("territory-120"))
        val first = inboxDelivery(existing, seenIds = emptySet(), notify = inboxMayNotify(true, hasBaseline = false, enabled = true, canPost = true))
        assertTrue(first.notify.isEmpty())
        assertEquals(setOf("territory-90", "territory-120"), first.seenIds)
        val later = inboxDelivery(existing + item("holder-left"), seenIds = first.seenIds, notify = true)
        assertEquals(listOf("holder-left"), later.notify.map(InboxNotification::id))

    }

    /** Android's notifications as [InboxNotificationCoordinator.apply] sees them. */
    private class FakePosting(
        var allowed: Boolean = true,
        val refuse: Set<String> = emptySet(),
    ) : InboxNotificationPosting {
        val published = mutableListOf<String>()
        val rewritten = mutableListOf<String>()
        val cancelled = mutableListOf<String>()

        /** What Android shows now, by item id. */
        val showing = mutableMapOf<String, String>()
        var summaries = 0

        override fun canPost(): Boolean = allowed

        override fun publish(item: InboxNotification): Boolean =
            (item.id !in refuse).also { shown ->
                if (shown) {
                    published += item.id
                    showing[item.id] = item.body
                }
            }

        override fun shownTexts(): Map<String, String> = showing.toMap()

        override fun rewrite(item: InboxNotification): Boolean {
            if (item.id !in showing) return false
            rewritten += item.id
            showing[item.id] = item.body
            return true
        }

        override fun cancel(itemId: String) {
            cancelled += itemId
            showing -= itemId
        }

        override fun publishSummary(
            items: List<InboxNotification>,
            posted: Set<String>,
            cancelled: Set<String>,
        ): Boolean {
            summaries++
            return true
        }
    }

    private fun store() = InboxNotificationStore(SecureSessionStoreCacheTest.InMemorySharedPreferences())

    private fun feed(vararg ids: String, version: String = "a".repeat(32)) =
        JsonCodec.inboxFeed(inbox(*ids.map { inboxItem(it) }.toTypedArray())).copy(version = version, versionToken = "t".repeat(64))

    @Test
    fun applyingTheFirstAnswerOfAConnectionNotifiesNothingAndLaterItemsNotify() {
        val store = store()
        val posting = FakePosting()
        val order = InboxFeedOrder()
        fun apply(feed: InboxFeed, notify: Boolean, device: String = "device-1") =
            InboxNotificationCoordinator.apply(store, posting, order, device, feed, notify, order.ticket())

        // The background check itself asks, on a connection with nothing recorded yet.
        assertNull(store.lastVersion("device-1"))
        assertTrue(apply(feed("territory-90", "territory-120"), notify = true))
        assertEquals(emptyList<String>(), posting.published)
        assertEquals(setOf("territory-90", "territory-120"), store.seen("device-1"))
        assertEquals("a".repeat(32), store.lastVersion("device-1"))
        assertEquals("t".repeat(64), store.versionToken("device-1"))

        // What comes after that first answer notifies, once.
        val later = feed("territory-90", "territory-120", "holder-left", version = "b".repeat(32))
        assertTrue(apply(later, notify = true))
        assertEquals(listOf("holder-left"), posting.published)
        assertTrue(apply(later, notify = true))
        assertEquals(listOf("holder-left"), posting.published)

        // The app's own loads record without notifying.
        assertTrue(apply(feed("territory-90", "holder-left", "new-part", version = "c".repeat(32)), notify = false))
        assertEquals(listOf("holder-left"), posting.published)
        // An item that is gone has its notification removed.
        assertEquals(listOf("territory-120"), posting.cancelled)
        assertEquals(setOf("territory-90", "holder-left", "new-part"), store.seen("device-1"))

        // Another connection starts from nothing again.
        assertNull(store.lastVersion("device-2"))
        assertTrue(apply(feed("other-1"), notify = true, device = "device-2"))
        assertEquals(listOf("holder-left"), posting.published)
    }

    @Test
    fun aNoticeWhoseTalkMovedIsWrittenAgainInItsNotificationWithoutASecondAlert() {
        val store = store()
        val posting = FakePosting()
        val order = InboxFeedOrder()
        var version = 'a'
        fun says(day: String) = "Ada Example can’t do No. 8 Seek Peace (Speaker) on $day."
        fun check(day: String, notify: Boolean = true, read: Boolean = false) {
            val moved = inboxItem("talk", kind = "\"publisher_request\"", category = "\"public_talk\"", body = "\"${says(day)}\"")
                .let { if (read) it.replace("\"readAt\": null", "\"readAt\": \"2026-12-01T10:00:00Z\"") else it }
            val feed = JsonCodec.inboxFeed(inbox(moved, inboxItem("other"))).copy(version = "${version++}".repeat(32))
            assertTrue(InboxNotificationCoordinator.apply(store, posting, order, "device-1", feed, notify, order.ticket()))
            assertEquals(feed.version, store.lastVersion("device-1"))
        }
        assertTrue(InboxNotificationCoordinator.apply(store, posting, order, "device-1", feed("old"), true, order.ticket()))
        check("Sun 27 Jan 2030")
        assertEquals(listOf("talk", "other"), posting.published)
        assertEquals(emptyList<String>(), posting.rewritten)

        // The talk moves: the same notification says the new day, and nobody is alerted again.
        check("Sun 3 Feb 2030")
        assertEquals(says("Sun 3 Feb 2030"), posting.showing["talk"])
        // So it does when the app, which never notifies, is the one that reads it.
        check("Sun 10 Feb 2030", notify = false)
        assertEquals(says("Sun 10 Feb 2030"), posting.showing["talk"])
        // Nothing is written while it says the same, nor for the item that did not change.
        check("Sun 10 Feb 2030")
        assertEquals(listOf("talk", "talk"), posting.rewritten)
        assertEquals(listOf("talk", "other"), posting.published)

        // Dismissed on the phone: it does not come back with the next day.
        posting.showing -= "talk"
        check("Sun 17 Feb 2030")
        assertNull(posting.showing["talk"])
        // Read on another device: its notification goes, whatever it said.
        posting.showing["talk"] = says("Sun 10 Feb 2030")
        check("Sun 17 Feb 2030", read = true)
        assertNull(posting.showing["talk"])
        assertEquals(listOf("talk", "talk"), posting.rewritten)
        assertEquals(listOf("talk", "other"), posting.published)

        // Android's own side needs Android to run: the same notification at its own time, silently, if it still shows.
        val grouped = Files.readString(
            MeetingsContractHarness.findRepositoryFile(
                "android-app/app/src/main/java/za/org/congregationassistant/notifications/GroupedNotificationPublisher.kt",
            ),
        )
        val rewrite = grouped.substringAfter("fun rewrite(item: T): Boolean {").substringBefore("\n    }\n")
        assertTrue(rewrite.contains("val shown = showing()[itemId(item)] ?: return false"))
        assertTrue(rewrite.contains("notify(itemId(item), config.notificationId, build(item, replaces = shown))"))
        val silent = grouped.substringAfter("internal fun build(").substringAfter("if (replaces != null) {").substringBefore("}")
        listOf("setWhen(replaces.`when`)", "setOnlyAlertOnce(true)", "setSilent(true)").forEach { assertTrue(it, silent.contains(it)) }
        assertTrue(grouped.substringAfter("fun publish(item: T)").substringBefore("\n\n").contains("build(item))"))
    }

    @Test
    fun anItemAndroidDidNotShowStaysUnseenAndTheSwitchAndAndroidDecide() {
        val store = store()
        val order = InboxFeedOrder()
        val refusing = FakePosting(refuse = setOf("b"))
        assertTrue(InboxNotificationCoordinator.apply(store, refusing, order, "d", feed("a"), true, order.ticket()))
        assertTrue(InboxNotificationCoordinator.apply(store, refusing, order, "d", feed("a", "b", "c"), true, order.ticket()))
        assertEquals(listOf("c"), refusing.published)
        // Not shown, so not seen: the next check tries it again.
        assertEquals(setOf("a", "c"), store.seen("d"))
        val showing = FakePosting()
        assertTrue(InboxNotificationCoordinator.apply(store, showing, order, "d", feed("a", "b", "c"), true, order.ticket()))
        assertEquals(listOf("b"), showing.published)

        // Notifications not allowed in Android: recorded as seen, nothing posted.
        val blocked = FakePosting(allowed = false)
        assertTrue(InboxNotificationCoordinator.apply(store, blocked, order, "d", feed("a", "b", "c", "e"), true, order.ticket()))
        assertEquals(emptyList<String>(), blocked.published)
        // The switch off: the same.
        assertTrue(store.setNotificationsEnabled(false))
        val off = FakePosting()
        assertTrue(InboxNotificationCoordinator.apply(store, off, order, "d", feed("a", "b", "c", "e", "f"), true, order.ticket()))
        assertEquals(emptyList<String>(), off.published)

        // An answer older than the newest one applied is dropped whole.
        val stale = order.ticket()
        val newest = order.ticket()
        assertTrue(store.setNotificationsEnabled(true))
        assertTrue(InboxNotificationCoordinator.apply(store, off, order, "d", feed("a"), true, newest))
        assertFalse(InboxNotificationCoordinator.apply(store, off, order, "d", feed("a", "z"), true, stale))
        assertEquals(setOf("a"), store.seen("d"))
    }

    @Test
    fun theCheckIsPlannedWhenTheConnectedLoadEndsWithoutTheInboxBeingOpened() {
        val scopes = listOf("profile:read", "assignments:self")
        assertTrue(inboxCheckWanted(enabled = true, scopes = scopes))
        assertFalse(inboxCheckWanted(enabled = false, scopes = scopes))
        // A phone that is not linked to a person has no inbox.
        assertFalse(inboxCheckWanted(enabled = true, scopes = listOf("profile:read", "schedule:read")))

        val viewModel = source("ui/AppViewModel.kt")
        // Every load that read the assignments plans it: connecting, and the first load after an update.
        val read = viewModel.substringAfter("private fun onAssignmentsRead(deviceId: String) {").substringBefore("\n    }\n")
        assertTrue(read.contains("scheduleInboxCheck()"))
        assertTrue(read.indexOf("scheduleInboxCheck()") < read.indexOf("if (!notificationCoordinator.reminderDefaultsDue()) return"))
        assertEquals(2, Regex("""onAssignmentsRead\(current\.deviceId\)""").findAll(viewModel).count())
        val schedule = viewModel.substringAfter("private fun scheduleInboxCheck() {").substringBefore("\n    }\n")
        assertTrue(schedule.contains("InboxNotificationWorkScheduler.schedule(app)"))
        assertTrue(schedule.contains("InboxNotificationWorkScheduler.catchUpAfterUnlock(app)"))
        // Both connected loads make the signed inbox request the check needs, with the
        // other requests: a phone that reads its own assignments, not an open Inbox, decides.
        assertEquals(
            2,
            Regex("""async \{\s*captureRequest \{ inboxIfChanged\(""").findAll(viewModel).count(),
        )
        assertTrue(viewModel.contains("val inboxRequest = if (!scheduleOnly && loadPlan.ownAssignments) {"))
        assertTrue(viewModel.contains("val inboxRequest = if (includeOwnAssignments) {"))
        // A process that has shown no inbox yet always signs for it, which saves the check token.
        val ifChanged = viewModel.substringAfter("private suspend fun inboxIfChanged(").substringBefore("\n    }\n")
        assertTrue(ifChanged.contains("if (shown != null && token != null && cachedVersion != null &&"))
        assertTrue(ifChanged.trimEnd().endsWith("return api.inbox()"))
        // Its answer is recorded without notifying.
        assertTrue(viewModel.contains("InboxNotificationCoordinator.apply(app, deviceId, feed, notify = false, stamp = ticket)"))
    }

    @Test
    fun aCheckSkippedBehindTheLockScreenIsMadeUpForAtTheNextUnlock() {
        assertTrue(inboxCatchUpAfterUnlockDue(enabled = true, skippedWhileLocked = true))
        assertFalse(inboxCatchUpAfterUnlockDue(enabled = true, skippedWhileLocked = false))
        assertFalse(inboxCatchUpAfterUnlockDue(enabled = false, skippedWhileLocked = true))

        // The worker's mark, kept until an unlocked check or the catch-up takes it off.
        val store = store()
        assertFalse(store.skippedWhileLocked())
        assertTrue(store.setSkippedWhileLocked(true))
        assertTrue(store.setSkippedWhileLocked(true))
        assertTrue(store.skippedWhileLocked())

        // The app is opened and the phone unlocked at once: one check, and the mark is gone.
        var enqueued = 0
        repeat(3) { InboxNotificationWorkScheduler.catchUpAfterUnlock(store) { enqueued++ } }
        assertEquals(1, enqueued)
        assertFalse(store.skippedWhileLocked())

        // A check that meets the lock again is made up for again.
        assertTrue(store.setSkippedWhileLocked(true))
        InboxNotificationWorkScheduler.catchUpAfterUnlock(store) { enqueued++ }
        assertEquals(2, enqueued)

        // With the switch off nothing is asked for, and the mark waits.
        assertTrue(store.setSkippedWhileLocked(true))
        assertTrue(store.setNotificationsEnabled(false))
        InboxNotificationWorkScheduler.catchUpAfterUnlock(store) { enqueued++ }
        assertEquals(2, enqueued)
        assertTrue(store.skippedWhileLocked())

        // Disconnecting forgets the mark and keeps the person's switch.
        assertTrue(store.clear())
        assertFalse(store.skippedWhileLocked())
        assertFalse(store.notificationsEnabled())
    }

    @Test
    fun theUnlockIsListenedForOnceAtATime() {
        val heard = mutableListOf<() -> Unit>()
        var stopped = 0
        var ran = 0
        val listener = OneShotUnlockListener(
            register = { unlocked ->
                heard += unlocked
                val stop: () -> Unit = { stopped++ }
                stop
            },
            onUnlock = { ran++ },
        )
        assertFalse(listener.armed)
        // Two skipped checks (the inbox and the report reminder) register one receiver.
        listener.arm()
        listener.arm()
        assertEquals(1, heard.size)
        assertTrue(listener.armed)

        // The unlock stops the listening and runs the catch-up once, however often it is told.
        heard[0]()
        heard[0]()
        assertEquals(1, stopped)
        assertEquals(1, ran)
        assertFalse(listener.armed)

        // A check that meets the lock later listens for the next unlock.
        listener.arm()
        assertEquals(2, heard.size)
        heard[1]()
        assertEquals(2, ran)
        assertEquals(2, stopped)
    }

    @Test
    fun theUnlockReceiverCanBeSentAndroidsOwnBroadcastAndNeedsNothingInTheManifest() {
        // Android's lock screen, not the system process, sends the unlock: a receiver that
        // is not exported is not sent it.
        assertEquals(ContextCompat.RECEIVER_EXPORTED, UnlockCatchUp.RECEIVER_FLAGS)
        assertEquals(0, UnlockCatchUp.RECEIVER_FLAGS and ContextCompat.RECEIVER_NOT_EXPORTED)
        val manifest = Files.readString(MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/AndroidManifest.xml"))
        assertFalse(manifest.contains("USER_PRESENT"))
        assertFalse(manifest.contains("SCHEDULE_EXACT_ALARM"))
        assertFalse(manifest.contains("USE_EXACT_ALARM"))
        assertFalse(manifest.contains("RECEIVE_BOOT_COMPLETED"))
    }

    @Test
    fun theSettingsTextsSayWhatTheSwitchesCover() {
        assertTrue(INBOX_NOTIFICATION_INFO.contains("territory card reminders"))
        assertTrue(INBOX_NOTIFICATION_EXPLANATION.contains("territory card reminders"))
        assertTrue(MONTHLY_REPORT_REMINDER_EXPLANATION.startsWith("On when your congregation uses report reminders"))
        // Short enough to wrap in a row beside a switch at the largest text size.
        assertTrue(INBOX_NOTIFICATION_EXPLANATION.length <= 40)
        assertTrue(MONTHLY_REPORT_REMINDER_EXPLANATION.length <= 80)
        val settings = source("ui/screens/SettingsScreen.kt")
        assertTrue(settings.contains("explanation = INBOX_NOTIFICATION_EXPLANATION,"))
        assertTrue(settings.contains("explanation = MONTHLY_REPORT_REMINDER_EXPLANATION,"))
    }
}
