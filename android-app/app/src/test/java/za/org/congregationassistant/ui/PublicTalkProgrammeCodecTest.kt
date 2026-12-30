package za.org.congregationassistant.ui

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec

class PublicTalkProgrammeCodecTest {
    @Test
    fun programmeUsesFictionalSpeakersAndKeepsSuggestionsOffByDefault() {
        val raw = JSONObject()
            .put("suggestionsEnabled", false)
            .put(
                "outlines",
                org.json.JSONArray().put(
                    JSONObject().put("id", "outline-1").put("number", 1).put("title", "How Well Do You Know God?").put("active", true),
                ),
            )
            .put(
                "speakers",
                org.json.JSONArray().put(
                    JSONObject()
                        .put("id", "marcus")
                        .put("name", "Marcus Bennett")
                        .put("approved", true)
                        .put("elder", true)
                        .put("ministerialServant", false)
                        .put("outlineIds", org.json.JSONArray().put("outline-1")),
                ),
            )
            .put("visitingSpeakers", org.json.JSONArray())
            .put("awayTalks", org.json.JSONArray())
            .put("suggestions", org.json.JSONArray())
            .toString()

        val programme = JsonCodec.publicTalkProgramme(raw)
        assertFalse(programme.suggestionsEnabled)
        assertEquals(1, programme.outlines.single().number)
        assertEquals("Marcus Bennett", programme.speakers.single().name)
        assertTrue(programme.speakers.single().approved)
    }

    @Test
    fun ownOutlinesLeavePendingUnsetUntilTheServerSendsIt() {
        val raw = """
            {"enabled":true,"approved":true,"outlines":[{"id":"outline-8","number":8,"title":"Outline eight","active":true}],"selected":["outline-8"]}
        """.trim()
        val own = JsonCodec.ownPublicTalkOutlines(raw)
        assertEquals(listOf("outline-8"), own.selected)
        assertNull(own.pending)
    }
}
