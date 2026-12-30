package za.org.congregationassistant.notifications

import za.org.congregationassistant.data.CanonicalJson
import za.org.congregationassistant.data.CongregationMessage

/*
 * Which notices were opened on this phone, for the top of the Overview. A notice counts as opened
 * only while it says what it said then, so one whose time or place was corrected is new again.
 * The web app follows the same rule, and both test it against
 * contracts/fixtures/mobile-overview-notices-v1.json. The map is notice id to [noticeFingerprint],
 * or to "" when only the id is known: the app before 0.84.0 kept no more than that.
 */

/**
 * A short code for what a person reads of a notice: its title, its text and its files in their
 * order. Not when it was changed, its pin, its category or its dates: those also change without a
 * word of it being different. Only the code is kept on the phone, never the words.
 */
internal fun noticeFingerprint(message: CongregationMessage): String {
    val text = message.body.ifEmpty { ONLY_A_FILE }
    val read = CanonicalJson.encode(listOf(message.title, text, message.attachments.map { it.id }))
    return CanonicalJson.sha256Hex(read.toByteArray(Charsets.UTF_8)).take(FINGERPRINT_LENGTH)
}

private const val FINGERPRINT_LENGTH = 16

/**
 * What an app before 0.95.0 read as the text of a notice that is only a document, and made its code
 * from (FILE_ONLY_TEXT in WordPress). A notice opened there is not new again after the update.
 */
private const val ONLY_A_FILE = "See the attached file."

/** No notice id has one. */
private const val SEPARATOR = ' '

/** The opened notices as [savedOpenedNotices] wrote them, or as an older app did. */
internal fun readOpenedNotices(saved: Set<String>): Map<String, String> =
    saved.associate { it.substringBefore(SEPARATOR) to it.substringAfter(SEPARATOR, missingDelimiterValue = "") }

internal fun savedOpenedNotices(opened: Map<String, String>): Set<String> =
    opened.mapTo(mutableSetOf()) { (id, fingerprint) -> if (fingerprint.isEmpty()) id else "$id$SEPARATOR$fingerprint" }

/** Those of [showing] that were opened as they are now, by their ids. */
internal fun openedNoticeIds(opened: Map<String, String>, showing: List<CongregationMessage>): Set<String> =
    showing.filter { message -> opened[message.id]?.let { it.isEmpty() || it == noticeFingerprint(message) } == true }
        .mapTo(mutableSetOf(), CongregationMessage::id)

/**
 * The opened notices brought up to date with WordPress's answer: one that has gone is forgotten,
 * and an id on its own is taken as opened with what the notice says now.
 */
internal fun openedNoticesNow(opened: Map<String, String>, showing: List<CongregationMessage>): Map<String, String> =
    showing.mapNotNull { message ->
        opened[message.id]?.let { message.id to it.ifEmpty { noticeFingerprint(message) } }
    }.toMap()
