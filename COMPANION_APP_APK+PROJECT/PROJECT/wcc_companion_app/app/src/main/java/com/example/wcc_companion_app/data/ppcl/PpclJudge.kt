package com.example.wcc_companion_app.data.ppcl

import java.math.BigDecimal
import java.math.RoundingMode
import java.time.LocalDate
import java.time.LocalDateTime

/** One reading as the person typed it (a set's parameter). Samples only for a number with sampleCount > 1. */
data class PpclReading(
    val value: String = "",
    val samples: List<String> = emptyList(),
    val checked: Boolean = false,
    val comment: String = "",
)

/**
 * CA-22: the server's judging of a reading (inc/ppcl_execute.php:443-587 ppcl_exe_judge), mirrored on the phone to
 * colour it and to say what is missing before the record is sent. The server judges again and its answer is kept.
 */
object PpclJudge {

    enum class Status { PASS, FAIL, NA }
    enum class Problem { NOT_A_NUMBER, OFF_STEP, SAMPLES_INCOMPLETE, REQUIRED, TOO_LONG, NOT_AN_OPTION, NOT_YES_NO, BAD_DATE, BAD_TIME, BAD_DATETIME }
    enum class Oos { BELOW, ABOVE, BOTH }

    data class Result(
        val status: Status,
        /** an error refuses the registration (422) - never a result */
        val problem: Problem? = null,
        val oos: Oos? = null,
        /** what an engineer's approval is bound to (ppcl_approval_value; samples joined by ";") - only when out of limits */
        val approvalValue: String? = null,
    ) {
        /** Out of limits and well formed: only an engineer's approval lets it be registered. */
        val needsApproval: Boolean get() = status == Status.FAIL && problem == null && oos != null
    }

    private val NUMERIC = Regex("^[+-]?(\\d+(\\.\\d*)?|\\.\\d+)([eE][+-]?\\d+)?$")
    private val DATE = Regex("^\\d{4}-\\d{2}-\\d{2}$")
    private val TIME = Regex("^([01]\\d|2[0-3]):[0-5]\\d(:[0-5]\\d)?$")
    private val DATETIME = Regex("^\\d{4}-\\d{2}-\\d{2}T([01]\\d|2[0-3]):[0-5]\\d(:[0-5]\\d)?$")

    /** PHP is_numeric of a trimmed value (no comma decimals, no units) - the page's own mirror uses the same pattern. */
    fun number(s: String): Double? = s.trim().takeIf { NUMERIC.matches(it) }?.toDoubleOrNull()?.takeIf { it.isFinite() }

    /** ppcl_approval_value (inc/ppcl_override.php:21-28): a number as "%.10F" without trailing zeros, "-0" = "0". */
    fun canon(s: String): String {
        val n = number(s) ?: return s.trim()
        val t = BigDecimal(n).setScale(10, RoundingMode.HALF_EVEN).stripTrailingZeros().toPlainString()
        return if (t == "-0") "0" else t
    }

    fun judge(p: PpclParam, r: PpclReading): Result {
        val empty = when (p.type) {
            PpclType.CHECKBOX -> !r.checked
            PpclType.NUMBER -> if (p.sampleCount > 1) r.samples.none { it.isNotBlank() } else r.value.isBlank()
            else -> r.value.isBlank()
        }
        if (empty) {
            // a required checkbox must be ticked; anything else required must be filled (:582-584)
            return if (p.required) Result(Status.NA, Problem.REQUIRED) else Result(Status.NA)
        }
        return when (p.type) {
            PpclType.NUMBER -> if (p.sampleCount > 1) samples(p, r) else single(p, r.value)
            PpclType.CHECKBOX -> Result(Status.PASS)
            PpclType.YESNO -> when (r.value.trim().lowercase()) {
                "yes", "y", "1", "true" -> Result(Status.PASS)
                "no", "n", "0", "false" -> Result(Status.FAIL)          // a FAIL no engineer can approve (:531-532)
                else -> Result(Status.FAIL, Problem.NOT_YES_NO)
            }
            PpclType.SELECT -> if (p.options.isEmpty() || r.value.trim() in p.options) Result(Status.PASS) else Result(Status.FAIL, Problem.NOT_AN_OPTION)
            PpclType.DATE -> if (DATE.matches(r.value.trim()) && runCatching { LocalDate.parse(r.value.trim()) }.isSuccess) Result(Status.PASS) else Result(Status.FAIL, Problem.BAD_DATE)
            PpclType.TIME -> if (TIME.matches(r.value.trim())) Result(Status.PASS) else Result(Status.FAIL, Problem.BAD_TIME)
            PpclType.DATETIME -> if (DATETIME.matches(r.value.trim()) && runCatching { LocalDateTime.parse(r.value.trim()) }.isSuccess) Result(Status.PASS) else Result(Status.FAIL, Problem.BAD_DATETIME)
            PpclType.TEXT, PpclType.TEXTAREA -> {
                // counted on the untrimmed text, in characters (:567-580)
                val n = r.value.codePointCount(0, r.value.length)
                if (n > (p.varLength ?: 2000) || n > 2000) Result(Status.FAIL, Problem.TOO_LONG) else Result(Status.PASS)
            }
        }
    }

    private fun single(p: PpclParam, s: String): Result {
        val v = number(s) ?: return Result(Status.FAIL, Problem.NOT_A_NUMBER)
        if (!onStep(v, p)) return Result(Status.FAIL, Problem.OFF_STEP)
        val oos = direction(v, p) ?: return Result(Status.PASS)
        return Result(Status.FAIL, oos = oos, approvalValue = canon(s))
    }

    /** Every sample is judged against the limits; their mean is only stored (:456-497). */
    private fun samples(p: PpclParam, r: PpclReading): Result {
        val given = (0 until p.sampleCount).map { r.samples.getOrNull(it).orEmpty().trim() }
        if (given.any { it.isEmpty() }) return Result(Status.FAIL, Problem.SAMPLES_INCOMPLETE)
        val values = given.map { number(it) ?: return Result(Status.FAIL, Problem.NOT_A_NUMBER) }
        if (values.any { !onStep(it, p) }) return Result(Status.FAIL, Problem.OFF_STEP)
        val dirs = values.mapNotNull { direction(it, p) }.toSet()
        if (dirs.isEmpty()) return Result(Status.PASS)
        val oos = if (Oos.BELOW in dirs && Oos.ABOVE in dirs) Oos.BOTH else dirs.first()
        return Result(Status.FAIL, oos = oos, approvalValue = given.joinToString(";") { canon(it) })
    }

    /** min first (:422-427); a null limit is no limit. */
    private fun direction(v: Double, p: PpclParam): Oos? = when {
        p.min != null && v < p.min -> Oos.BELOW
        p.max != null && v > p.max -> Oos.ABOVE
        else -> null
    }

    /** The step grid from min (or 0), in exact decimals (:403-419). */
    fun onStep(v: Double, p: PpclParam): Boolean {
        val step = p.step ?: return true
        val base = p.min ?: 0.0
        val dec = maxOf(decimals(step), decimals(v), decimals(base), 6)
        val scale = BigDecimal.TEN.pow(dec)
        val si = BigDecimal(step).multiply(scale).setScale(0, RoundingMode.HALF_UP)
        if (si.signum() == 0) return true
        val d = BigDecimal(v - base).multiply(scale).setScale(0, RoundingMode.HALF_UP)
        return d.remainder(si).signum() == 0
    }

    /** Digits after the point of sprintf('%.10F', |x|) without trailing zeros. */
    private fun decimals(x: Double): Int {
        val t = BigDecimal(Math.abs(x)).setScale(10, RoundingMode.HALF_UP).stripTrailingZeros()
        return maxOf(t.scale(), 0)
    }

    /** A set's (and the record's) result (:808-813): any FAIL, else all N/A, else PASS. */
    fun overall(results: List<Result>): Status = when {
        results.any { it.status == Status.FAIL } -> Status.FAIL
        results.all { it.status == Status.NA } -> Status.NA
        else -> Status.PASS
    }
}
