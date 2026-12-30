package za.org.congregationassistant.data

import org.json.JSONArray
import org.json.JSONObject

/**
 * The Cart Witnessing meeting whose groups take turns in
 * contracts/fixtures/mobile-field-service-meetings-v1.json ("groupTurns"), as the bundle WordPress
 * sends holds it: beside the ordinary meetings, with its dates of the six weeks among the others.
 */
internal object GroupTurnsFixture {
    val harness = MeetingsContractHarness("contracts/fixtures/mobile-field-service-meetings-v1.json")
    val section: JSONObject = harness.fixture.getJSONObject("groupTurns")

    /** For an account that manages every group, with the groups of the list. [change] edits the meeting first. */
    fun bundleJson(change: (JSONObject) -> Unit = {}): JSONObject {
        val arrangement = harness.copy(section.getJSONObject("arrangement")).also(change)
        val dates = arrangement.getJSONObject("groupTurns").getJSONArray("dates")
        val keys = section.getJSONArray("meetingsInBundle").let { keys -> List(keys.length()) { keys.getString(it) } }
        return harness.copy(harness.fixture.getJSONObject("bundle")).apply {
            put("to", section.getJSONObject("bundleQuery").getString("to"))
            put("canManageAllGroups", true)
            put("groupTurnsSupported", section.getBoolean("groupTurnsSupported"))
            put("now", section.getString("now"))
            put("groups", JSONArray((1..4).map { JSONObject().put("id", it).put("name", "Group $it") }))
            getJSONArray("arrangements").put(arrangement)
            (0 until dates.length()).map(dates::getJSONObject).filter { it.getString("key") in keys }.forEach { date ->
                getJSONArray("meetings").put(JSONObject(date.toString()))
            }
        }
    }

    fun bundle(change: (JSONObject) -> Unit = {}): FieldServiceMeetingsBundle =
        JsonCodec.fieldServiceMeetingsBundle(bundleJson(change).toString())

    /** The same bundle for an account that looks after Group 1 only. */
    fun groupOverseerBundle(): FieldServiceMeetingsBundle {
        val overseer = section.getJSONObject("groupOverseer")
        return JsonCodec.fieldServiceMeetingsBundle(
            bundleJson().put("canManageAllGroups", overseer.getBoolean("canManageAllGroups")).put("groups", overseer.getJSONArray("groups")).toString(),
        )
    }

    val FieldServiceMeetingsBundle.turnsMeeting: FieldServiceArrangement
        get() = arrangements.single { it.id == "fsm-arr-turns-1" }

    /** The date of the turns meeting on [date], as the bundle's meeting says it. */
    fun FieldServiceMeetingsBundle.turnsDate(date: String): FieldServiceMeeting =
        requireNotNull(turnsMeeting.groupTurns).dates.single { it.date == date }

    fun request(name: String): JSONObject = section.getJSONObject("requests").getJSONObject(name).getJSONObject("request")
}
