package za.org.congregationassistant.ui.screens

import java.io.File
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.PioneerHoursEntry
import za.org.congregationassistant.data.PioneerHoursYear

/**
 * The calendar of Pioneer hours: its grid of weeks, the month it opens on and pages to, the
 * days that can be tapped, and what a day shows and says. The year is the one the plugin and
 * the web app are tested with (contracts/fixtures/mobile-pioneer-hours-v1.json): today is
 * Sunday 13 December 2026.
 */
class PioneerHoursCalendarTest {
    private val fixture = MeetingsContractHarness("contracts/fixtures/mobile-pioneer-hours-v1.json").fixture
    private val year = read("overview")
    private val lastYear = read("overviewPreviousYear")

    private fun read(name: String): PioneerHoursYear =
        requireNotNull(JsonCodec.pioneerHours(fixture.getJSONObject(name).toString()))

    private fun day(value: String): LocalDate = LocalDate.parse(value)

    // ---- The grid --------------------------------------------------------------------

    @Test
    fun `weeks run from Monday to Sunday, as the schedule's do`() {
        assertEquals(DayOfWeek.MONDAY, PIONEER_CALENDAR_FIRST_DAY)
        assertEquals(
            listOf(
                DayOfWeek.MONDAY,
                DayOfWeek.TUESDAY,
                DayOfWeek.WEDNESDAY,
                DayOfWeek.THURSDAY,
                DayOfWeek.FRIDAY,
                DayOfWeek.SATURDAY,
                DayOfWeek.SUNDAY,
            ),
            pioneerCalendarWeekdays(),
        )
        assertEquals(listOf("Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"), pioneerCalendarWeekdayNames())
    }

    @Test
    fun `a month is laid out in whole weeks with the other months' days left blank`() {
        // December 2026 starts on a Tuesday and ends on a Thursday: five weeks.
        val december = pioneerCalendarWeeks(YearMonth.of(2026, 12))
        assertEquals(5, december.size)
        assertEquals(listOf(null, day("2026-12-01"), day("2026-12-02"), day("2026-12-03"), day("2026-12-04"), day("2026-12-05"), day("2026-12-06")), december[0])
        assertEquals(listOf(day("2026-12-28"), day("2026-12-29"), day("2026-12-30"), day("2026-12-31"), null, null, null), december[4])
        // February 2027 starts on a Monday and has 28 days: exactly four weeks, no blank.
        val february = pioneerCalendarWeeks(YearMonth.of(2027, 2))
        assertEquals(4, february.size)
        assertTrue(february.flatten().none { it == null })
        assertEquals(day("2027-02-01"), february[0][0])
        assertEquals(day("2027-02-28"), february[3][6])
        // August 2026 starts on a Saturday and has 31 days: six weeks.
        val august = pioneerCalendarWeeks(YearMonth.of(2026, 8))
        assertEquals(6, august.size)
        assertEquals(listOf(null, null, null, null, null, day("2026-08-01"), day("2026-08-02")), august[0])
        assertEquals(listOf(day("2026-08-31"), null, null, null, null, null, null), august[5])
        // A leap February that starts on a Sunday.
        assertEquals(listOf(null, null, null, null, null, null, day("2032-02-01")), pioneerCalendarWeeks(YearMonth.of(2032, 2))[0])
    }

    @Test
    fun `every month of both service years has each of its days once, under its own weekday`() {
        (year.months + lastYear.months).forEach { month ->
            val period = YearMonth.of(month.year, month.month)
            val weeks = pioneerCalendarWeeks(period)
            assertTrue(period.toString(), weeks.size in 4..6 && weeks.all { it.size == 7 })
            assertEquals(period.toString(), List(period.lengthOfMonth()) { period.atDay(it + 1) }, weeks.flatten().filterNotNull())
            weeks.forEach { week ->
                week.forEachIndexed { column, date ->
                    if (date != null) assertEquals(date.toString(), pioneerCalendarWeekdays()[column], date.dayOfWeek)
                }
                // No week is all blanks.
                assertTrue(period.toString(), week.any { it != null })
            }
        }
    }

    // ---- The month shown -------------------------------------------------------------

    @Test
    fun `the calendar opens on the congregation's month, or on August of last service year`() {
        assertEquals("2026-12", pioneerMonthKey(pioneerCalendarStartMonth(year)))
        assertEquals("2026-8", pioneerMonthKey(pioneerCalendarStartMonth(lastYear)))
        // On the first day of a service year it opens on September.
        val firstDay = year.copy(today = day("2026-09-01"))
        assertEquals("2026-9", pioneerMonthKey(pioneerCalendarStartMonth(firstDay)))
        // A date before the year shown (the clocks disagree): its first month, never a crash.
        assertEquals("2026-9", pioneerMonthKey(pioneerCalendarStartMonth(year.copy(today = day("2026-08-31")))))

        // Nothing paged to yet, or a month of the other service year: where it opens.
        assertEquals("2026-12", pioneerMonthKey(pioneerCalendarMonth(year, null)))
        assertEquals("2026-12", pioneerMonthKey(pioneerCalendarMonth(year, "2026-8")))
        assertEquals("2026-10", pioneerMonthKey(pioneerCalendarMonth(year, "2026-10")))
        // A month still to come can be looked at; its days cannot be tapped.
        assertEquals("2027-3", pioneerMonthKey(pioneerCalendarMonth(year, "2027-3")))
    }

    @Test
    fun `paging stops at September and at August of the service year shown`() {
        val september = year.months.first()
        val august = year.months.last()
        assertNull(pioneerCalendarNeighbour(year, september, -1))
        assertEquals("2026-10", pioneerCalendarNeighbour(year, september, 1)?.let(::pioneerMonthKey))
        assertEquals("2027-7", pioneerCalendarNeighbour(year, august, -1)?.let(::pioneerMonthKey))
        assertNull(pioneerCalendarNeighbour(year, august, 1))
        // December to January crosses the calendar year inside the service year.
        assertEquals("2027-1", pioneerCalendarNeighbour(year, year.months[3], 1)?.let(::pioneerMonthKey))
        // Twelve months are reached from September, one step at a time.
        val walked = generateSequence(september) { pioneerCalendarNeighbour(year, it, 1) }.toList()
        assertEquals(year.months, walked)
        // A month of the other service year has no neighbour here.
        assertNull(pioneerCalendarNeighbour(year, lastYear.months[5], 1))
        assertNull(pioneerCalendarNeighbour(year, lastYear.months[5], -1))
    }

    // ---- The days that can be tapped -------------------------------------------------

    @Test
    fun `the month paged to holds until the shown service year really changes`() {
        // Paged back to October in this service year: it stays for as long as that year is
        // shown, which is what choosing the year already shown or a failed load leaves.
        assertEquals(10, pioneerCalendarMonth(year, year.serviceYear, "2026-10").month)
        assertEquals(2026 to 9, pioneerCalendarMonth(year, year.serviceYear, "2026-9").let { it.year to it.month })
        // Last service year loads: its calendar opens on its own month, August.
        assertEquals(2026 to 8, pioneerCalendarMonth(lastYear, year.serviceYear, "2026-10").let { it.year to it.month })
        // Back in this service year without paging in between, it opens on December again.
        assertEquals(2026 to 12, pioneerCalendarMonth(year, lastYear.serviceYear, "2026-3").let { it.year to it.month })
        assertEquals(3, pioneerCalendarMonth(lastYear, lastYear.serviceYear, "2026-3").month)
        // Nothing paged yet, or paged in a year that was never noted: where it opens.
        assertEquals(12, pioneerCalendarMonth(year, null, null).month)
        assertEquals(12, pioneerCalendarMonth(year, null, "2026-10").month)

        // The screen clears nothing itself: the year switch only asks for the year, and the
        // paged month is noted with the service year it was paged in.
        val dialog = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/screens/PioneerHoursDialog.kt").readText()
        val switch = dialog.substringAfter("item(key = \"years\")").substringBefore("item(key = \"progress\")")
        assertTrue(switch.contains("onSelect = { index -> year.serviceYears.getOrNull(index)?.let(onSelectYear) }"))
        assertFalse(switch.contains("calendarMonth"))
        assertFalse(dialog.contains("calendarMonth = null"))
        assertTrue(dialog.contains("month = pioneerCalendarMonth(year, calendarYear, calendarMonth)"))
        assertTrue(dialog.contains("calendarYear = year.serviceYear"))
    }

    @Test
    fun `a day can be tapped from 1 September of the year shown to today, never later`() {
        assertTrue(pioneerDayCanBeEntered(year, day("2026-09-01")))
        assertTrue(pioneerDayCanBeEntered(year, day("2026-12-12")))
        assertTrue(pioneerDayCanBeEntered(year, year.today))
        assertFalse(pioneerDayCanBeEntered(year, year.today.plusDays(1)))
        assertFalse(pioneerDayCanBeEntered(year, day("2027-08-31")))
        assertFalse(pioneerDayCanBeEntered(year, day("2026-08-31")))
        // Last service year: every day of it, and none of this one.
        assertTrue(pioneerDayCanBeEntered(lastYear, day("2025-09-01")))
        assertTrue(pioneerDayCanBeEntered(lastYear, day("2026-08-31")))
        assertFalse(pioneerDayCanBeEntered(lastYear, day("2026-09-01")))
        assertFalse(pioneerDayCanBeEntered(lastYear, day("2025-08-31")))
        // It is the same range the day form and WordPress use.
        val range = requireNotNull(pioneerEntryRange(year))
        pioneerCalendarWeeks(YearMonth.of(2026, 12)).flatten().filterNotNull().forEach { date ->
            assertEquals(date.toString(), date in range, pioneerDayCanBeEntered(year, date))
        }
        // The new day is offered once an answer brings the congregation's new date.
        assertTrue(pioneerDayCanBeEntered(year.copy(today = day("2026-12-14")), day("2026-12-14")))
    }

    // ---- What a day shows and says ---------------------------------------------------

    @Test
    fun `a cell shows the time in short form`() {
        assertEquals("2 h 30", pioneerShortDuration(150))
        assertEquals("2 h", pioneerShortDuration(120))
        assertEquals("30 min", pioneerShortDuration(30))
        assertEquals("12 h 5", pioneerShortDuration(725))
        assertEquals("24 h", pioneerShortDuration(1440))
        assertEquals("0 h", pioneerShortDuration(0))

        assertNull(pioneerCalendarCellTime(null))
        // The time in the ministry ...
        assertEquals("2 h", pioneerCalendarCellTime(year.entryOn(day("2026-12-02"))))
        assertEquals("3 h", pioneerCalendarCellTime(year.entryOn(day("2026-09-19"))))
        // ... and none on a day that has only credit hours: its mark and its label say them.
        assertNull(pioneerCalendarCellTime(year.entryOn(day("2026-12-05"))))
        assertEquals("2 h 30", pioneerCalendarCellTime(PioneerHoursEntry(day("2026-12-08"), 150, 60, "", "ldc")))
    }

    @Test
    fun `a day says its weekday, date, hours and credit hours in the fixture's words`() {
        val wording = fixture.getJSONObject("wording")
        fun worded(key: String, day: String, hours: String = "", credit: String = ""): String =
            wording.getString(key).replace("{day}", day).replace("{hours}", hours).replace("{credit}", credit)

        assertEquals("Tuesday 8 December", pioneerCalendarDayName(day("2026-12-08")))
        assertEquals(
            "Tuesday 8 December, 2 h 30 min, credit 1 h",
            pioneerCalendarDayLabel(day("2026-12-08"), PioneerHoursEntry(day("2026-12-08"), 150, 60, "", "ldc")),
        )
        assertEquals(
            worded("dayLabelCredit", "Saturday 19 September", "3 h", "1 h"),
            pioneerCalendarDayLabel(day("2026-09-19"), year.entryOn(day("2026-09-19"))),
        )
        assertEquals(
            worded("dayLabel", "Wednesday 2 December", "2 h"),
            pioneerCalendarDayLabel(day("2026-12-02"), year.entryOn(day("2026-12-02"))),
        )
        assertEquals("Wednesday 2 December, 2 h", pioneerCalendarDayLabel(day("2026-12-02"), year.entryOn(day("2026-12-02"))))
        assertEquals(
            worded("dayLabelCreditOnly", "Saturday 5 December", credit = "3 h"),
            pioneerCalendarDayLabel(day("2026-12-05"), year.entryOn(day("2026-12-05"))),
        )
        assertEquals("Saturday 5 December, credit 3 h", pioneerCalendarDayLabel(day("2026-12-05"), year.entryOn(day("2026-12-05"))))
        assertNull(year.entryOn(day("2026-12-08")))
        assertEquals(worded("dayLabelEmpty", "Tuesday 8 December"), pioneerCalendarDayLabel(day("2026-12-08"), null))
        assertEquals("Tuesday 8 December, no hours", pioneerCalendarDayLabel(day("2026-12-08"), null))
    }

    @Test
    fun `under the grid are the shown month's totals, as WordPress added them up`() {
        val wording = fixture.getJSONObject("wording").getString("monthTotals")
        assertEquals(wording.replace("{hours}", "2 h").replace("{credit}", "3 h"), pioneerMonthTotalsLabel(year.months[3]))
        assertEquals("Hours 2 h · Credit 3 h", pioneerMonthTotalsLabel(year.months[3]))
        assertEquals("Hours 7 h · Credit 1 h", pioneerMonthTotalsLabel(year.months[0]))
        assertEquals("Hours 0 h · Credit 0 h", pioneerMonthTotalsLabel(year.months[4]))
        assertEquals("Hours 23 h 30 min · Credit 8 h", pioneerMonthTotalsLabel(year.months[3].copy(minutes = 1410, creditMinutes = 480)))
    }

    // ---- The grid on screen ----------------------------------------------------------

    @Test
    fun `the grid marks today and credit hours by more than colour, and a day to come cannot be tapped`() {
        val calendar = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/screens/PioneerHoursCalendar.kt").readText()
        val cell = calendar.substringAfter("private fun RowScope.PioneerCalendarDay(").substringBefore("// ---- The credit view")
        // Each day is one button that says the whole day; a day to come is disabled, not only dimmed.
        assertTrue(cell.contains("enabled = canBeOpened && enabled,"))
        assertTrue(cell.contains("role = Role.Button,"))
        assertTrue(cell.contains("contentDescription = label"))
        assertTrue(cell.contains(".alpha(if (canBeOpened) 1f else DIMMED_DAY_ALPHA)"))
        // Today: a frame, bold and said. Credit hours: a mark of their own, and said in the label.
        assertTrue(cell.contains("Modifier.border(TODAY_FRAME_WIDTH"))
        assertTrue(cell.contains("if (today) stateDescription = \"Today\""))
        assertTrue(cell.contains("if (allowCredit && entry != null && entry.creditMinutes > 0) PioneerCreditMark()"))
        val grid = calendar.substringAfter("internal fun PioneerHoursCalendar(").substringBefore("private fun PioneerCreditMark()")
        assertTrue(grid.contains("today = date == year.today,"))
        assertTrue(grid.contains("canBeEntered = pioneerDayCanBeEntered(year, date),"))
        assertTrue(grid.contains("canBeOpened = pioneerDayCanBeOpened(year, date),"))
        // For a regular pioneer a day can be opened exactly when it can be entered.
        listOf("2026-09-01", "2026-12-13", "2026-12-14", "2027-08-31", "2026-08-31").map(::day).forEach { date ->
            assertEquals(date.toString(), pioneerDayCanBeEntered(year, date), pioneerDayCanBeOpened(year, date))
            assertFalse(pioneerDayIsReadOnly(year, date))
        }
        assertTrue(grid.contains("canGoPrevious = previous != null,"))
        assertTrue(grid.contains("canGoNext = next != null,"))
        assertTrue(grid.contains("pioneerMonthTotalsLabel(month, allowCredit = year.allowCredit)"))
    }

    @Test
    fun `auxiliary pioneer calendar opens on latest approved month up to today and skips unapproved months`() {
        val aux = read("auxiliaryOverview")
        // Approved months in fixture are 2026-12 and 2027-04; today is 2026-12-13.
        assertEquals("2026-12", pioneerMonthKey(pioneerCalendarStartMonth(aux)))
        val dec = requireNotNull(aux.months.firstOrNull { it.year == 2026 && it.month == 12 })
        val apr = requireNotNull(aux.months.firstOrNull { it.year == 2027 && it.month == 4 })
        assertNull(pioneerCalendarNeighbour(aux, dec, -1))
        assertEquals("2027-4", pioneerCalendarNeighbour(aux, dec, 1)?.let(::pioneerMonthKey))
        assertEquals("2026-12", pioneerCalendarNeighbour(aux, apr, -1)?.let(::pioneerMonthKey))
        assertNull(pioneerCalendarNeighbour(aux, apr, 1))

        // When no approved month has started yet, opens on earliest upcoming approved month.
        val upcomingOnly = aux.copy(
            today = day("2026-11-15"),
            months = aux.months.map { it.copy(approved = it.year == 2027 && it.month == 4) },
        )
        assertEquals("2027-4", pioneerMonthKey(pioneerCalendarStartMonth(upcomingOnly)))
        assertFalse(pioneerDayCanBeEntered(aux, day("2026-11-05")))
        assertTrue(pioneerDayCanBeEntered(aux, day("2026-12-05")))
    }

    @Test
    fun `a month an auxiliary pioneer is no longer approved for is paged to and listed, read-only`() {
        val stopped = read("auxiliaryReadOnlyOverview")
        val november = stopped.months.single { it.year == 2026 && it.month == 11 }
        val december = stopped.months.single { it.year == 2026 && it.month == 12 }
        assertTrue(november.approved && !november.readOnly)
        assertTrue(!december.approved && december.readOnly)
        assertEquals(15, december.goalHours)
        assertEquals(240, december.minutes)
        assertEquals(360, stopped.totalMinutes)

        // The calendar pages through both months and the table lists both; no other month shows.
        assertEquals(listOf("2026-11", "2026-12"), pioneerShownMonths(stopped).map(::pioneerMonthKey))
        assertEquals("2026-12", pioneerMonthKey(pioneerCalendarStartMonth(stopped)))
        assertEquals("2026-11", pioneerCalendarNeighbour(stopped, december, -1)?.let(::pioneerMonthKey))
        assertNull(pioneerCalendarNeighbour(stopped, december, 1))
        assertEquals("2026-12", pioneerCalendarNeighbour(stopped, november, 1)?.let(::pioneerMonthKey))

        // Nothing can be added or changed in December; the day that holds hours opens to be read or removed.
        assertFalse(pioneerDayCanBeEntered(stopped, day("2026-12-05")))
        assertFalse(pioneerDayCanBeEntered(stopped, day("2026-12-06")))
        assertTrue(pioneerDayIsReadOnly(stopped, day("2026-12-05")))
        assertTrue(pioneerDayCanBeOpened(stopped, day("2026-12-05")))
        assertFalse(pioneerDayCanBeOpened(stopped, day("2026-12-06")))
        assertNull(pioneerMonthEntryRange(stopped, december))
        // November is still approved: as any month of an auxiliary pioneer.
        assertTrue(pioneerDayCanBeEntered(stopped, day("2026-11-08")))
        assertFalse(pioneerDayIsReadOnly(stopped, day("2026-11-07")))
        assertEquals(day("2026-11-30"), pioneerLatestEnterableDate(stopped))
        // A month that was never approved and holds nothing is neither.
        assertFalse(pioneerDayCanBeOpened(stopped, day("2026-10-03")))

        // The fixture's sentence says why, in place of the hint, the goal choice and the form.
        val sentence = fixture.getJSONObject("auxiliaryWording").getString("readOnlyMonth")
        assertEquals(sentence, PIONEER_READ_ONLY_MONTH_MESSAGE)
        assertEquals(sentence, pioneerCalendarHint(stopped, december))
        assertEquals("Tap a day to add or change its hours.", pioneerCalendarHint(stopped, november))
        assertEquals("Tap a day to add or change its hours.", pioneerCalendarHint(year, year.months[3]))
        assertEquals("Hours 4 h", pioneerMonthTotalsLabel(december, allowCredit = stopped.allowCredit))

        val dialog = File(System.getProperty("user.dir"), "src/main/java/za/org/congregationassistant/ui/screens/PioneerHoursDialog.kt").readText()
        // A tapped day of the read-only month opens the read-only view, never the form.
        val opened = dialog.substringAfter("val defaultDate = existing?.date").substringBefore("PioneerEntryDialog(")
        assertTrue(opened.contains("if (existing != null && pioneerDayIsReadOnly(year, existing.date)) {"))
        assertTrue(opened.contains("PioneerReadOnlyDayDialog("))
        val readOnlyDay = dialog.substringAfter("private fun PioneerReadOnlyDayDialog(").substringBefore("private fun PioneerRemoveDialog(")
        assertTrue(readOnlyDay.contains("PIONEER_READ_ONLY_MONTH_MESSAGE"))
        assertTrue(readOnlyDay.contains("Text(\"Remove\")"))
        assertFalse(readOnlyDay.contains("Text(\"Save\")"))
        // The goal can be chosen only in an approved month, and the card says why otherwise.
        val goal = dialog.substringAfter("private fun PioneerMonthGoalChoice(").substringBefore("private fun PioneerMonthTable(")
        assertTrue(goal.contains("if (!year.isAuxiliary || !month.approved || year.monthGoalOptions.size < 2) return"))
        val card = dialog.substringAfter("private fun PioneerProgressCard(").substringBefore("private fun PioneerMonthGoalChoice(")
        assertTrue(card.indexOf("if (shownMonth != null && year.canEnterIn(shownMonth)) {") in 0 until card.indexOf("PioneerMonthGoalChoice("))
        assertTrue(card.indexOf("PioneerMonthGoalChoice(") in 0 until card.indexOf("PIONEER_READ_ONLY_MONTH_MESSAGE"))
        // In the table its days keep Remove and lose Change and "Add hours".
        val days = dialog.substringAfter("private fun PioneerMonthDays(").substringBefore("private fun PioneerEntryDialog(")
        assertTrue(days.contains("if (!canEnter) {\n            Text(PIONEER_READ_ONLY_MONTH_MESSAGE"))
        assertTrue(days.indexOf("if (canEnter) {\n                        OutlinedButton(") in 0 until days.indexOf("Text(\"Remove\")"))
        assertTrue(dialog.contains("val months = pioneerShownMonths(year)"))
    }
}
