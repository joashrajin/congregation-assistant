package za.org.congregationassistant.notifications.push

import java.nio.file.Files
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CanonicalJson
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.canonical
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.findRepositoryFile
import za.org.congregationassistant.data.PushSubscriptionInput
import za.org.congregationassistant.data.PushSubscriptionStatus
import za.org.congregationassistant.notifications.ParticipantNotificationSettings

class PushPolicyTest {
    private val endpoint = "https://fcm.googleapis.com/fcm/send/eExampleInstance:APA91bExampleAddress_-01"
    private val choices = PushChoices(messages = true, inbox = true, assignments = false, reports = true)
    private val now = 1_800_000_000_000L

    private fun registration(
        endpoint: String? = this.endpoint,
        accepted: String? = pushFingerprint(this.endpoint, choices),
        checkedAt: Long = now - 1_000,
    ) = PushRegistration(
        deviceId = "device-1",
        channel = "channel-1",
        vapid = "site-key",
        keys = WebPushKeys("private", "public", "auth"),
        endpoint = endpoint,
        accepted = accepted,
        checkedAt = checkedAt,
    )

    private fun status(subscribed: Boolean = true, key: String = "site-key") =
        PushSubscriptionStatus(vapidPublicKey = key, subscribed = subscribed, knowsReports = true)

    @Test
    fun `WordPress is asked only when something changed or the answer is old`() {
        assertFalse(pushCheckDue(registration(), choices, now))
        assertTrue(pushCheckDue(null, choices, now))
        assertTrue(pushCheckDue(registration(endpoint = null), choices, now))
        assertTrue(pushCheckDue(registration(accepted = null), choices, now))
        assertTrue(pushCheckDue(registration(), choices.copy(messages = false), now))
        assertTrue(pushCheckDue(registration(checkedAt = now - PUSH_CHECK_INTERVAL_MILLIS), choices, now))
        assertTrue("A clock set back", pushCheckDue(registration(checkedAt = now + 60_000), choices, now))
    }

    @Test
    fun `a new channel is started for a first registration, another site key and a dropped address`() {
        assertTrue(pushNeedsNewChannel(null, status()))
        assertTrue(pushNeedsNewChannel(registration(), status(key = "other-key")))
        assertTrue("WordPress dropped an address that stopped working", pushNeedsNewChannel(registration(), status(subscribed = false)))
        assertFalse("Not sent yet", pushNeedsNewChannel(registration(accepted = null), status(subscribed = false)))
        assertFalse(pushNeedsNewChannel(registration(), status()))
    }

    @Test
    fun `only a Google push address is handed on`() {
        assertTrue(isGooglePushEndpoint(endpoint))
        for (other in listOf(
            null,
            "",
            "http://fcm.googleapis.com/fcm/send/eExampleInstance:APA91bExampleAddress",
            "https://fcm.googleapis.com.example.org/fcm/send/eExampleInstance:APA91bExampleAddress",
            "https://example.org/fcm/send/eExampleInstance:APA91bExampleAddress",
            "$endpoint?next=https://example.org",
            "https://fcm.googleapis.com/fcm/send/short",
        )) {
            assertFalse("$other", isGooglePushEndpoint(other))
        }
    }

    @Test
    fun `the general card comes first whenever the check may not run or read at once`() {
        assertFalse(pushShowsCardFirst(credentialsLocked = false, online = true, sleeping = false, canRunAtOnce = true))
        assertTrue("Locked administrator phone", pushShowsCardFirst(true, online = true, sleeping = false, canRunAtOnce = true))
        assertTrue("No network", pushShowsCardFirst(false, online = false, sleeping = false, canRunAtOnce = true))
        assertTrue("Asleep", pushShowsCardFirst(false, online = true, sleeping = true, canRunAtOnce = true))
        assertTrue("Before Android 12", pushShowsCardFirst(false, online = true, sleeping = false, canRunAtOnce = false))
    }

    @Test
    fun `each push the phone cannot read posts the card once, also over an older card`() {
        val cardFirst = CheckSource(forPush = true, cardShown = true)
        val checkFirst = CheckSource(forPush = true, cardShown = false)
        // A later push to a locked administrator phone: the older card that still shows told nothing of it.
        assertEquals(GeneralCardStep.POST, generalCardStep(CheckOutcome.COULD_NOT_READ, checkFirst))
        assertEquals("One push, one alert", GeneralCardStep.LEAVE, generalCardStep(CheckOutcome.COULD_NOT_READ, cardFirst))
        assertEquals("A planned check says nothing", GeneralCardStep.LEAVE, generalCardStep(CheckOutcome.COULD_NOT_READ, CheckSource()))
        for (source in listOf(cardFirst, checkFirst, CheckSource())) {
            assertEquals(GeneralCardStep.CANCEL, generalCardStep(CheckOutcome.SETTLED, source))
        }
    }

    @Test
    fun `only a push whose own card was shown is read without a sound`() {
        val checkFirst = CheckSource(forPush = true, cardShown = false)
        assertFalse("An older card says nothing about newer news", checkFirst.quiet(cardSince = now, newest = now))
        assertFalse(checkFirst.quiet(cardSince = null, newest = now))
        val cardFirst = CheckSource(forPush = true, cardShown = true)
        assertTrue(cardFirst.quiet(cardSince = now, newest = now - 2_000))
        assertFalse("News from after the card, found by a check Android held back", cardFirst.quiet(cardSince = now, newest = now + 90_000))
        assertTrue("Swiped away, but heard", cardFirst.quiet(cardSince = null, newest = now))
        // A planned check catches up what a card has told, and nothing newer.
        assertTrue(CheckSource().quiet(cardSince = now, newest = now - 5_000))
        assertTrue("Two clocks never agree to the second", CheckSource().quiet(cardSince = now, newest = now + 20_000))
        assertTrue(CheckSource().quiet(cardSince = now, newest = null))
        assertFalse("A request stored after the card, whose own push waits two minutes", CheckSource().quiet(cardSince = now, newest = now + 90_000))
        assertFalse(CheckSource().quiet(cardSince = null, newest = now))
    }

    @Test
    fun `the newest news is found in either way WordPress writes a time`() {
        val noon = 1_797_768_000_000L
        assertEquals(noon, newestNewsAt(listOf("2026-12-20 11:59:00", "2026-12-20 12:00:00", "nonsense")))
        assertEquals(noon, newestNewsAt(listOf("2026-12-20T14:00:00+02:00", "2026-12-20T11:00:00Z")))
        assertNull(newestNewsAt(listOf("", "soon")))
        assertNull(newestNewsAt(emptyList()))
    }

    @Test
    fun `only the site's own answer keeps the card back`() {
        assertTrue("Read in the open app, or sent from this phone", pushHasNothingNew("v2", "v2"))
        assertFalse(pushHasNothingNew("v3", "v2"))
        assertFalse("Nothing read yet", pushHasNothingNew("v2", null))
        assertFalse("No answer", pushHasNothingNew(null, null))
        assertFalse("WordPress cannot tell", pushHasNothingNew("", ""))
    }

    @Test
    fun `a phone that may show no reminders wants no push for them`() {
        val reminders = ParticipantNotificationSettings(oneDayBeforeEnabled = true, monthlyReportEnabled = true)
        val allowed = pushChoices(messages = true, inbox = true, reminders = reminders, remindersCanShow = true)
        assertEquals(PushChoices(messages = true, inbox = true, assignments = true, reports = true), allowed)
        // The monthly report reminder switches itself on, also where notifications were refused.
        val refused = pushChoices(messages = false, inbox = false, reminders = reminders, remindersCanShow = false)
        assertFalse("No address at Google for a phone that shows nothing", refused.any)
        assertFalse(pushChoices(messages = false, inbox = false, reminders = null, remindersCanShow = true).any)
        // A week ahead is the phone's own reminder: WordPress pushes for today and tomorrow.
        val weekAhead = ParticipantNotificationSettings(sevenDaysBeforeEnabled = true)
        assertFalse(pushChoices(messages = false, inbox = false, reminders = weekAhead, remindersCanShow = true).any)
        assertTrue(
            pushChoices(false, false, ParticipantNotificationSettings(dailyEnabled = true), remindersCanShow = true).assignments,
        )
    }

    @Test
    fun `an unknown or broken push means nothing`() {
        for (payload in listOf(null, "", "[]", "not json", "{}", """{"type":7}""", """{"type":"something_new"}""", """{"type":"test"}""")) {
            assertNull("$payload", PushKind.fromPayload(payload))
        }
    }

    @Test
    fun `the request and the answer match the plugin`() {
        val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-android-push-v1.json")))
        val answer = fixture.getJSONObject("status")
        val status = JsonCodec.pushSubscriptionStatus(answer.toString())
        assertEquals(answer.getString("vapidPublicKey"), status.vapidPublicKey)
        assertTrue(status.subscribed && status.knowsReports)
        assertFalse(JsonCodec.pushSubscriptionStatus(JSONObject(answer.toString()).apply { remove("notifyReports") }.toString()).knowsReports)
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.pushSubscriptionStatus("""{"vapidPublicKey":"short","subscribed":true}""")
        }

        val expected = fixture.getJSONObject("subscription")
        val input = PushSubscriptionInput(
            endpoint = expected.getString("endpoint"),
            publicKey = expected.getJSONObject("keys").getString("p256dh"),
            auth = expected.getJSONObject("keys").getString("auth"),
            messages = true,
            assignments = false,
            inbox = true,
            reports = true,
        )
        assertTrue(isGooglePushEndpoint(input.endpoint))
        assertEquals(canonical(expected), CanonicalJson.encode(JsonCodec.pushSubscriptionBody(input)))
        assertFalse("An older plugin refuses it", "notifyReports" in JsonCodec.pushSubscriptionBody(input.copy(reports = null)))
    }
}
