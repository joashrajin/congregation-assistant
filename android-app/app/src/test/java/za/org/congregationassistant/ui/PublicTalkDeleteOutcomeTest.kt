package za.org.congregationassistant.ui

import java.io.IOException
import org.junit.Assert.assertEquals
import org.junit.Test
import za.org.congregationassistant.data.ApiException

/** What the phone does with WordPress's answer to Delete talk. */
class PublicTalkDeleteOutcomeTest {
    @Test
    fun aTalkAlreadyGoneCountsAsDeleted() {
        // Deleted in WordPress while it was open, or this phone's own delete
        // committed and its answer was lost: retrying must not fail forever.
        assertEquals(
            PublicTalkDeleteOutcome.ALREADY_GONE,
            publicTalkDeleteOutcome(ApiException(404, "clm_not_found", "Public talk not found.")),
        )
        assertEquals(PublicTalkDeleteOutcome.DELETED, publicTalkDeleteOutcome(null))
    }

    @Test
    fun aTalkChangedSinceItWasShownReloads() {
        assertEquals(
            PublicTalkDeleteOutcome.CHANGED,
            publicTalkDeleteOutcome(
                ApiException(409, "clm_version_conflict", "This public talk changed after you opened it. Refresh and try again."),
            ),
        )
    }

    @Test
    fun anOlderPluginAsksForAnUpdate() {
        assertEquals(
            PublicTalkDeleteOutcome.NEEDS_PLUGIN_UPDATE,
            publicTalkDeleteOutcome(ApiException(404, "rest_no_route", "No route was found matching the URL and request method.")),
        )
    }

    @Test
    fun everyOtherAnswerChangesNothing() {
        listOf(
            ApiException(401, "clm_mobile_auth_failed", "Mobile authentication failed."),
            ApiException(403, "clm_forbidden", "You are not allowed to perform this action."),
            // Only WordPress's own "not found" means the talk is gone; a proxy's 404 says nothing about it.
            ApiException(404, "not_found", "Not Found"),
            ApiException(409, "clm_talk_date_taken", "That date already has a public talk."),
            ApiException(500, "clm_internal_error", "The request could not be completed."),
            IOException("No connection"),
        ).forEach { failure ->
            assertEquals(failure.message, PublicTalkDeleteOutcome.NOT_DELETED, publicTalkDeleteOutcome(failure))
        }
    }
}
