package com.example.wcc_companion_app.ui.workorders

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import com.example.wcc_companion_app.data.remote.models.WorkOrderDto
import kotlinx.coroutines.delay
import java.time.LocalDate

/**
 * CA-109 (web section 19.3, OP-105): preventive orders exist up to two months before their day. They are ordinary
 * `Scheduled` orders with a day still to come, and stay apart from what is due today or late.
 */
object WorkOrderDays {

    /** Its day is still to come. One somebody started is today's work, whatever its day; no day counts as due. */
    fun isLater(status: String?, scheduledDate: String?, today: LocalDate): Boolean =
        status.equals("Scheduled", ignoreCase = true) &&
            day(scheduledDate)?.isAfter(today) == true

    /** The PC's rule (inc/workorders.php, OP-97): its day has passed and nobody has picked it up. */
    fun isOverdue(status: String?, scheduledDate: String?, today: LocalDate): Boolean =
        status.equals("Scheduled", ignoreCase = true) && day(scheduledDate)?.isBefore(today) == true

    /** CA-113 (David, 25 Dec 2026): somebody works on it, but its day has passed - only the date says so, in red. */
    fun isRunningLate(status: String?, scheduledDate: String?, today: LocalDate): Boolean =
        status.equals("In Progress", ignoreCase = true) && day(scheduledDate)?.isBefore(today) == true

    private fun day(date: String?): LocalDate? =
        date?.trim()?.take(10)?.let { runCatching { LocalDate.parse(it) }.getOrNull() }

    /** (due today, late or started; still to come) - each in the order it came. */
    fun split(orders: List<WorkOrderDto>, today: LocalDate): Pair<List<WorkOrderDto>, List<WorkOrderDto>> =
        orders.partition { !isLater(it.status, it.scheduled_date, today) }
}

/** Which work orders the rail shows. */
enum class WorkOrderView { ALL, MINE, LATER }

/** Today's date, also when the app stays open past midnight (looked at once a minute; a change only at midnight). */
@Composable
fun rememberToday(): LocalDate {
    var today by remember { mutableStateOf(LocalDate.now()) }
    LaunchedEffect(Unit) {
        while (true) {
            delay(60_000L)
            today = LocalDate.now()
        }
    }
    return today
}
