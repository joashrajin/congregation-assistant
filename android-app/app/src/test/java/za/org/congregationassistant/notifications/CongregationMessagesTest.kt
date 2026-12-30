package za.org.congregationassistant.notifications

import java.nio.file.Files
import java.nio.file.Path
import java.time.ZoneId
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.R
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CongregationMessage
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.ui.AppSession
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.MessageNotificationUiState
import za.org.congregationassistant.ui.NotificationAccessUiState
import za.org.congregationassistant.ui.ReminderPermissionUiState
import za.org.congregationassistant.ui.offerPermissionPrompt
import za.org.congregationassistant.ui.NavSlot
import za.org.congregationassistant.ui.availableTabs
import za.org.congregationassistant.ui.canSendMessages
import za.org.congregationassistant.ui.noticesMissingAfterLoad
import za.org.congregationassistant.ui.noticesTab
import za.org.congregationassistant.ui.screens.bannerMessages
import za.org.congregationassistant.ui.screens.messageSentLabel
import za.org.congregationassistant.ui.tabsFor
import za.org.congregationassistant.ui.withoutNoticeBoard
import za.org.congregationassistant.ui.wordPressUtcNow

class CongregationMessagesTest {
    private fun messageJson(
        id: String = "m-1",
        body: String = "\"Meeting moved to 7 pm.\\nBring a friend.\"",
        author: String = "\"Josh Rowan\"",
        createdAt: String = "\"2030-01-10 09:00:00\"",
        mine: String = "false",
    ) = """{"id": "$id", "body": $body, "authorName": $author, "createdAt": $createdAt,
        "expiresAt": "2030-01-17 09:00:00", "mine": $mine}"""

    private fun response(vararg messages: String, canSend: String = "true", version: String = "\"${"a".repeat(32)}\"") =
        """{"messages": [${messages.joinToString(",")}], "canSend": $canSend, "version": $version}"""

    private fun message(id: String, mine: Boolean = false) = CongregationMessage(
        id = id,
        body = "Body $id",
        authorName = "Josh Rowan",
        createdAt = "2030-01-10 09:00:00",
        expiresAt = "2030-01-17 09:00:00",
        mine = mine,
    )

    @Test
    fun parsesWhatWordPressSends() {
        val parsed = JsonCodec.congregationMessages(response(messageJson(), messageJson(id = "m-2", mine = "true")))

        assertEquals(listOf("m-1", "m-2"), parsed.messages.map { it.id })
        assertEquals("Meeting moved to 7 pm.\nBring a friend.", parsed.messages[0].body)
        assertEquals("Josh Rowan", parsed.messages[0].authorName)
        assertFalse(parsed.messages[0].mine)
        assertTrue(parsed.messages[1].mine)
        assertTrue(parsed.canSend)
        assertEquals("a".repeat(32), parsed.version)
        assertTrue(JsonCodec.congregationMessages(response(canSend = "false")).messages.isEmpty())
        // 500 characters, counted the way WordPress counts them.
        val emoji = "😀".repeat(500)
        assertEquals(1000, JsonCodec.congregationMessages(response(messageJson(body = "\"$emoji\""))).messages[0].body.length)
    }

    @Test
    fun rejectsAnythingItCouldNotShowSafely() {
        val invalid = listOf(
            response(*Array(51) { messageJson(id = "m-$it") }),
            response(messageJson(), messageJson()),
            response(messageJson(id = "../x")),
            response(messageJson(body = "\"\"")),
            response(messageJson(body = "\"   \"")),
            response(messageJson(body = "\"${"a".repeat(4001)}\"")),
            response(messageJson(body = "\"tab\\there\"")),
            response(messageJson(author = "\"Two\\nlines\"")),
            response(messageJson(author = "42")),
            response(messageJson(createdAt = "\"2030-01-10T09:00:00Z\"")),
            response(messageJson(mine = "\"no\"")),
            response(canSend = "\"yes\""),
            response(version = "\"short\""),
            """{"canSend": true, "version": "${"a".repeat(32)}"}""",
        )
        invalid.forEach { raw ->
            assertThrows(raw, IllegalArgumentException::class.java) { JsonCodec.congregationMessages(raw) }
        }
        assertEquals("b".repeat(32), JsonCodec.messagesVersion("""{"version": "${"b".repeat(32)}"}"""))
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.messagesVersion("""{"version": "ABC"}""") }
    }

    @Test
    fun parsesNoticeBoardFieldsAndAttachments() {
        val raw = """
            {
              "messages": [
                {
                  "id": "board-1",
                  "title": "Monthly Accounts Report",
                  "body": "Please review the attached report.",
                  "category": "accounts",
                  "isPinned": true,
                  "isStanding": true,
                  "audienceType": "elders",
                  "audienceGroupId": null,
                  "audienceLabel": "Elders",
                  "authorName": "Sam Secretary",
                  "createdAt": "2030-01-10 09:00:00",
                  "updatedAt": "2030-01-10 10:00:00",
                  "expiresAt": "9999-12-31 23:59:59",
                  "mine": true,
                  "attachments": [
                    {
                      "id": "att-1",
                      "fileName": "accounts-jan.pdf",
                      "mimeType": "application/pdf",
                      "byteSize": 24576,
                      "createdAt": "2030-01-10 09:00:00"
                    }
                  ]
                }
              ],
              "canSend": true,
              "version": "${"c".repeat(32)}",
              "attachmentsEnabled": true,
              "attachmentsSetupMessage": "",
              "groups": [{"id": 1, "label": "Group 1"}]
            }
        """.trimIndent()
        val parsed = JsonCodec.congregationMessages(raw)
        assertTrue(parsed.attachmentsEnabled)
        assertEquals(1, parsed.groups.size)
        val notice = parsed.messages.single()
        assertEquals("Monthly Accounts Report", notice.title)
        assertEquals("accounts", notice.category)
        assertTrue(notice.isPinned)
        assertTrue(notice.isStanding)
        assertEquals("elders", notice.audienceType)
        assertEquals("Elders", notice.audienceLabel)
        assertEquals(1, notice.attachments.size)
        assertEquals("accounts-jan.pdf", notice.attachments[0].fileName)
        assertEquals("application/pdf", notice.attachments[0].mimeType)
    }

    @Test
    fun aNoticeForTheEldersIsNotSavedAndItsTextIsNotInTheNotification() {
        fun raw(id: String, audience: String) =
            messageJson(id = id).replaceFirst("{", """{"title": "Title $id", "audienceType": "$audience", """)
        val answer = response(messageJson(id = "old"), raw("all", "all"), raw("elders", "elders"), raw("new", "overseers"))
        val shown = JsonCodec.congregationMessages(answer)
        // An audience this version does not know is never shown as everyone's.
        assertEquals(listOf("all", "all", "elders", "elders"), shown.messages.map { it.audienceType })

        val saved = JsonCodec.congregationMessages(JsonCodec.messagesForSavedCopy(answer))
        assertEquals(listOf("old", "all"), saved.messages.map { it.id })
        assertFalse("The next check has to read the whole list.", saved.version == shown.version)
        assertTrue(saved.canSend)

        val texts = shown.messages.map { message -> noticeNotification(message) { id, values -> "$id ${values.joinToString()}" } }
        assertEquals("${R.string.congregation_message_notification_title} Josh Rowan" to shown.messages[0].body, texts[0])
        assertEquals("Title all" to shown.messages[1].body, texts[1])
        texts.drop(2).forEach {
            assertFalse(it.first.contains("Title") || it.second.contains("Meeting moved"))
        }
    }

    @Test
    fun aNoticeWithoutATextSaysWhatItsFilesAre() {
        val file = NoticeAttachment("f-1", "Announcements.pdf", "application/pdf", 10L)
        val document = message("a").copy(title = "Announcements for January", body = "", attachments = listOf(file))
        fun told(message: CongregationMessage) = noticeNotification(message) { id, _ -> "$id" }
        assertEquals("Announcements for January" to "PDF document", told(document))
        assertEquals("2 PDF documents", told(document.copy(attachments = listOf(file, file.copy(id = "f-2")))).second)
        assertEquals(
            "${R.string.congregation_message_summary_title}" to "${R.string.congregation_message_elders_notification_text}",
            told(document.copy(audienceType = "elders")),
        )
    }

    @Test
    fun aSavedNoticeStopsShowingOnItsEndDate() {
        val board = JsonCodec.congregationMessages(response(messageJson()))
        assertEquals(1, board.stillShowing("2030-01-17 08:59:59").messages.size)
        assertTrue(board.stillShowing("2030-01-17 09:00:00").messages.isEmpty())
        assertEquals("2030-01-17 09:00:00", wordPressUtcNow(java.time.Instant.parse("2030-01-17T09:00:00.9Z")))
    }

    @Test
    fun notifiesOnlyAboutNewMessagesFromSomeoneElse() {
        val delivery = congregationMessageDelivery(
            showing = listOf(message("new"), message("seen"), message("own", mine = true)),
            seen = setOf("seen", "gone"),
            notify = true,
        )

        assertEquals(listOf("new"), delivery.notify.map { it.id })
        assertEquals(setOf("gone"), delivery.cancel)
        assertEquals(setOf("new", "seen", "own"), delivery.seen)
    }

    @Test
    fun theForegroundMarksWhatItShowsAsSeenWithoutNotifying() {
        val delivery = congregationMessageDelivery(
            showing = listOf(message("new")),
            seen = setOf("gone"),
            notify = false,
        )

        assertTrue(delivery.notify.isEmpty())
        assertEquals(setOf("gone"), delivery.cancel)
        assertEquals(setOf("new"), delivery.seen)
    }

    @Test
    fun sendMessageIsUnderMoreOnlyForPhonesThatMaySend() {
        val scopes = listOf("schedule:read", "assignments:self", "field-service:read")
        assertFalse(AppTab.MESSAGES in availableTabs(scopes))
        assertTrue(AppTab.MESSAGES in availableTabs(scopes, canSendMessages = true))
        assertEquals(AppTab.SETTINGS, availableTabs(scopes, canSendMessages = true).last())
        assertTrue(AppTab.MESSAGES in NavSlot.MORE.tabs)
    }

    @Test
    fun aReaderHasTheNoticeBoardAndStaysOnItAfterAReload() {
        val scopes = listOf("schedule:read", "assignments:self")
        val board = CongregationMessages(listOf(message("a")), canSend = false, version = "a".repeat(32))
        val reading = AppUiState(
            session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes),
            tab = AppTab.MESSAGES,
            messages = board,
        )

        assertTrue(AppTab.MESSAGES in reading.tabsFor(scopes))
        // Also when nothing is on it now, and when its notices are still to come or could not be
        // read: the board itself says so then, and offers to try again.
        assertTrue(AppTab.MESSAGES in reading.copy(messages = board.copy(messages = emptyList())).tabsFor(scopes))
        val unread = reading.copy(messages = null)
        assertTrue(AppTab.MESSAGES in unread.tabsFor(scopes))
        // A Group Overseer's phone without a schedule too, but not once WordPress answered that it has none.
        assertTrue(AppTab.MESSAGES in unread.tabsFor(listOf("session:self", "territories:cards:read")))
        assertFalse(AppTab.MESSAGES in unread.copy(noticesMissing = true).tabsFor(scopes))
        assertFalse(AppTab.MESSAGES in unread.tabsFor(listOf("territories:cards:read")))
        // Reading is not posting.
        assertFalse(reading.canSendMessages())

        // Both full loads, and the board's own refresh, leave him there.
        val source = Files.readString(repositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val adminLoad = source.substringAfter("private suspend fun loadConnectedDataNow(").substringBefore("private suspend fun loadParticipantData(")
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
        listOf(adminLoad, participantLoad).forEach { load ->
            assertTrue(load.substringAfter("val available = availableTabs(").substringBefore("state = state.copy(").contains("canReadNotices = "))
        }
        assertFalse(source.substringAfter("private suspend fun showMessages(").substringBefore("\n    }\n").contains("tab ="))
    }

    @Test
    fun onlyWordPressSayingItHasNoNoticesTakesTheBoardAway() {
        val board = CongregationMessages(listOf(message("a")), canSend = false, version = "a".repeat(32))
        val noRoute = Result.failure<CongregationMessages>(ApiException(404, "rest_no_route", "No route was found."))
        val busy = Result.failure<CongregationMessages>(ApiException(429, "rate_limited", "Too many requests."))
        assertTrue(noticesMissingAfterLoad(false, noRoute))
        assertFalse(noticesMissingAfterLoad(false, busy))
        assertFalse(noticesMissingAfterLoad(false, Result.failure(java.io.IOException("offline"))))
        // What was known stays through a load that did not ask, or was not answered.
        assertTrue(noticesMissingAfterLoad(true, null))
        assertTrue(noticesMissingAfterLoad(true, busy))
        assertFalse(noticesMissingAfterLoad(true, Result.success(board)))

        // Read on its own, with the board open: it goes, and its page does not stay.
        val scopes = listOf("schedule:read", "assignments:self")
        val reading = AppUiState(session = AppSession("device-1", DeviceMode.PARTICIPANT, scopes), tab = AppTab.MESSAGES)
        assertEquals(AppTab.ASSIGNMENTS, reading.withoutNoticeBoard().tab)
        assertFalse(AppTab.MESSAGES in reading.withoutNoticeBoard().tabsFor(scopes))
        assertEquals(AppTab.SCHEDULE, reading.copy(tab = AppTab.SCHEDULE).withoutNoticeBoard().tab)
        // Notices already on it stay with it.
        assertEquals(AppTab.MESSAGES, reading.copy(messages = board).withoutNoticeBoard().tab)
    }

    @Test
    fun aTappedNoticeNotificationOpensTheNoticeBoardOnEveryPhoneThatHasOne() {
        fun phone(mode: DeviceMode, vararg scopes: String) = AppUiState(
            session = AppSession("device-1", mode, scopes.toList()),
            moreOpen = true,
        )
        val administrator = phone(DeviceMode.ADMIN, "schedule:read", "schedule:swap")
        val publisher = phone(DeviceMode.PARTICIPANT, "schedule:read", "assignments:self", "session:self")
        // No Overview, and no schedule either.
        val territoryOnly = phone(DeviceMode.PARTICIPANT, "session:self", "territories:cards:read", "territories:request")
        val board = CongregationMessages(listOf(message("a")), canSend = false, version = "a".repeat(32))
        listOf(administrator, publisher, territoryOnly).forEach { phone ->
            // Before the first load has them, with a notice opened before, and with one still to read.
            listOf(phone, phone.copy(messages = board, hiddenMessageIds = setOf("a")), phone.copy(messages = board)).forEach {
                assertEquals(AppTab.MESSAGES, it.noticesTab())
            }
        }
        // An older plugin has no notices: the first screen, which also closes More.
        assertEquals(AppTab.ASSIGNMENTS, administrator.copy(noticesMissing = true).noticesTab())
        assertEquals(AppTab.ASSIGNMENTS, publisher.copy(noticesMissing = true).noticesTab())
        assertEquals(AppTab.TERRITORIES, territoryOnly.copy(noticesMissing = true).noticesTab())
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }

    @Test
    fun aPhoneWithoutAnOverviewShowsMessagesItHasNotHidden() {
        val messages = CongregationMessages(listOf(message("a"), message("b")), canSend = false, version = "a".repeat(32))

        assertEquals(listOf("b"), bannerMessages(messages, hidden = setOf("a")).map { it.id })
        assertTrue(bannerMessages(null, emptySet()).isEmpty())
    }

    @Test
    fun theSentTimeIsShownInThePhonesTimeZone() {
        val johannesburg = ZoneId.of("Africa/Johannesburg")
        assertEquals("Sent Thu 10 Jan, 11:00", messageSentLabel("2030-01-10 09:00:00", johannesburg, true, Locale.UK))
        assertEquals("Sent Thu 10 Jan, 2:30 pm", messageSentLabel("2030-01-10 12:30:00", johannesburg, false, Locale.UK))
        assertEquals("Sent recently", messageSentLabel("not a time", ZoneId.of("UTC"), true, Locale.UK))
    }

    @Test
    fun theOverviewOffersNotificationsOnlyWhileAndroidWillShowItsDialog() {
        val needs = MessageNotificationUiState(permission = ReminderPermissionUiState.NEEDS_ANDROID_PERMISSION)
        val askable = NotificationAccessUiState(status = NotificationAccess.ASK, askedOnConnection = true)
        assertTrue(needs.offerPermissionPrompt(askable))
        assertFalse(needs.copy(promptDismissed = true).offerPermissionPrompt(askable))
        assertFalse(needs.copy(enabled = false).offerPermissionPrompt(askable))
        assertFalse(MessageNotificationUiState().offerPermissionPrompt(askable))
        assertFalse(
            MessageNotificationUiState(permission = ReminderPermissionUiState.BLOCKED_IN_ANDROID_SETTINGS)
                .offerPermissionPrompt(askable),
        )
        // Android won't show its dialog any more, so the card's button would do nothing.
        assertFalse(needs.offerPermissionPrompt(askable.copy(status = NotificationAccess.REFUSED)))
        // Never before, or in the same run as, the one-time ask after connecting.
        assertFalse(needs.offerPermissionPrompt(askable.copy(askedOnConnection = false)))
        assertFalse(needs.offerPermissionPrompt(askable.copy(askedThisRun = true)))
        // The one-time card already says where to turn them on; the prompt waits for it to go.
        assertFalse(needs.offerPermissionPrompt(askable.copy(offerSettingsCard = true)))
    }

    @Test
    fun postedMessagesGoOnlyWhenTheConnectionIsReallyGone() {
        assertTrue(messageConnectionIsGone(hasSession = false, credentialsLocked = false))
        // A locked administrator phone still has its connection; it just cannot read it yet.
        assertFalse(messageConnectionIsGone(hasSession = false, credentialsLocked = true))
        assertFalse(messageConnectionIsGone(hasSession = true, credentialsLocked = false))
        assertFalse(messageConnectionIsGone(hasSession = true, credentialsLocked = true))
    }

    @Test
    fun theNotificationOpensTheMessagesDeepLink() {
        assertEquals(
            ParticipantNotificationDestination.MESSAGES,
            ParticipantNotificationDeepLink.parse(ParticipantNotificationDeepLink.MESSAGES_URI),
        )
    }
}
