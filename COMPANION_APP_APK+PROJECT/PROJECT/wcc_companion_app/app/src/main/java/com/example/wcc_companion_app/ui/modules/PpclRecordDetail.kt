package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.jsonText
import com.google.gson.JsonElement
import com.google.gson.JsonObject

/**
 * CA-22 Record detail: one registered PPCL checklist, built from the record payload records.php already
 * returns (inc/ppcl_execute.php ppcl_exe_build_record, lines 1313-1400). Read-only.
 *
 * The top-level parameterResults are the authoritative readings (the web record page treats them so,
 * inc/ppcl_records.php:264-305), grouped by setId; setResults add each set's verdict and signer.
 * Out of limits = a reading with limitOverride.approved: registration refuses one without an engineer's
 * approval, and the approval does not turn it into a PASS.
 */
data class PpclRecordDetail(
    val title: String,
    val subtitle: String?,
    val status: String?,
    val voided: Boolean,
    val header: List<Pair<String, String>>,
    val sections: List<Section>,
) {
    /** The verdict in the app's language, for text; [status] stays the raw PASS / FAIL (colour key). */
    val statusLabel: String? get() = resultLabel(status)

    data class Section(val name: String, val status: String?, val signedBy: String?, val readings: List<Reading>) {
        val statusLabel: String? get() = resultLabel(status)
    }

    data class Reading(
        val label: String,
        val value: String,
        val limits: String?,
        val status: String?,
        val samples: String?,
        val outOfLimits: String?,
        val special: Boolean,
        val comment: String?,
        /** CA-111: what happened with a value that was out of its limits, in order; empty when it never was. */
        val history: List<HistoryLine> = emptyList(),
    ) {
        val statusLabel: String? get() = resultLabel(status)
    }

    /** One step of a value's history: [tone] is PASS, FAIL, ASK or null (the colour), [extra] the limits, note or reason. */
    data class HistoryLine(val text: String, val extra: String?, val at: String?, val tone: String?)

    companion object {
        /** PASS / FAIL in the app's language (CA-17); any other server word as sent. */
        fun resultLabel(status: String?): String? = when (status?.uppercase()) {
            "PASS" -> ModuleText.s(R.string.mod_ppcl_stat_pass).uppercase()
            "FAIL" -> ModuleText.s(R.string.mod_ppcl_stat_fail).uppercase()
            else -> status
        }

        private fun JsonObject.arr(key: String): List<JsonObject> =
            get(key)?.takeIf { it.isJsonArray }?.asJsonArray?.filter { it.isJsonObject }?.map { it.asJsonObject }.orEmpty()

        private fun JsonElement?.num(): Double? =
            this?.takeIf { it.isJsonPrimitive }?.let { runCatching { it.asDouble }.getOrNull() }

        private fun n(v: Double?): String = ModuleRailItems.num(v)

        /** The reading as the operator gave it (inc/ppcl_execute.php:787-797 + the value rules per type). */
        private fun valueOf(p: JsonObject): String {
            val v = p.get("value")
            val unit = p.jsonText("unit")
            return when {
                v == null || !v.isJsonPrimitive -> "—"
                v.isJsonPrimitive && v.asJsonPrimitive.isBoolean -> if (v.asBoolean) ModuleText.s(R.string.mod_rec_ticked) else ModuleText.s(R.string.mod_rec_not_ticked)
                v.isJsonPrimitive && v.asJsonPrimitive.isNumber -> n(v.asDouble) + (unit?.let { " $it" } ?: "")
                else -> v.asString.trim().ifEmpty { "—" }.let { t ->
                    when {
                        p.jsonText("type") == "number" && t != "—" -> "$t${unit?.let { " $it" } ?: ""}"
                        // the server stores a yes/no answer as "Yes" / "No" (inc/ppcl_execute.php:530-531)
                        p.jsonText("type") == "yesno" && t == "Yes" -> ModuleText.s(R.string.mod_rec_value_yes)
                        p.jsonText("type") == "yesno" && t == "No" -> ModuleText.s(R.string.mod_rec_value_no)
                        else -> t
                    }
                }
            }
        }

        private fun limitsOf(p: JsonObject): String? {
            val lo = p.get("min").num()
            val hi = p.get("max").num()
            val unit = p.jsonText("unit")?.let { " $it" } ?: ""
            val base = when {
                lo != null && hi != null -> "${n(lo)} – ${n(hi)}$unit"
                lo != null -> "≥ ${n(lo)}$unit"
                hi != null -> "≤ ${n(hi)}$unit"
                else -> return null
            }
            return if (p.jsonText("lineOverrideApplied") == "true") ModuleText.s(R.string.mod_rec_this_line, base) else base
        }

        /** Why a request was withdrawn: the server's codes (inc/ppcl_override_queue.php); another code as sent. */
        private fun whyWithdrawn(code: String): String = when (code) {
            "remeasured" -> ModuleText.s(R.string.mod_rec_why_remeasured)
            "device" -> ModuleText.s(R.string.mod_rec_why_device)
            "operator" -> ModuleText.s(R.string.mod_rec_why_operator)
            "supervisor" -> ModuleText.s(R.string.mod_rec_why_supervisor)
            "config" -> ModuleText.s(R.string.mod_rec_why_config)
            "line_off" -> ModuleText.s(R.string.mod_rec_why_line_off)
            else -> code
        }

        /**
         * CA-111 (web section 18, OP-112): `history[]` as the server put it together, in its order and with the web's
         * own wording (inc/ppcl_history.php ppcl_hist_lines). An event the app does not know is left out.
         */
        private fun historyOf(p: JsonObject): List<HistoryLine> {
            var before = false
            val lines = p.arr("history").mapNotNull { e ->
                val raw = e.jsonText("value")
                val value = when (raw) {
                    null -> "—"
                    "Yes" -> ModuleText.s(R.string.mod_rec_value_yes)
                    "No" -> ModuleText.s(R.string.mod_rec_value_no)
                    else -> listOfNotNull(raw, e.jsonText("unit")).joinToString(" ")
                }
                val who = e.jsonText("byName") ?: "—"
                val why = e.jsonText("reason")
                val at = e.jsonText("at")?.replace('T', ' ')?.take(16)
                when (e.jsonText("event")) {
                    "reading" -> {
                        val bad = e.jsonText("status") == "FAIL"
                        val again = e.jsonText("again") == "true"
                        val text = when {
                            raw == null -> ModuleText.s(R.string.mod_rec_hist_cleared)
                            bad && again -> ModuleText.s(R.string.mod_rec_hist_again_bad, value)
                            bad && before -> ModuleText.s(R.string.mod_rec_hist_changed_bad, value)
                            bad -> ModuleText.s(R.string.mod_rec_hist_bad, value)
                            again -> ModuleText.s(R.string.mod_rec_hist_again_ok, value)
                            else -> ModuleText.s(R.string.mod_rec_hist_corrected, value)
                        }
                        before = true
                        val limits = if (bad) limitsOf(e)?.let { ModuleText.s(R.string.mod_rec_limits, it) } else null
                        HistoryLine(text, limits, at, if (raw == null) null else if (bad) "FAIL" else "PASS")
                    }
                    "request" -> HistoryLine(ModuleText.s(R.string.mod_rec_hist_sent, value), e.jsonText("note")?.let(ModuleText::data), at, "ASK")   // isolated: an English note must not turn an Arabic line around
                    "approve" -> HistoryLine(ModuleText.s(R.string.mod_pc_approved_by, who, why ?: "—"), null, at, "PASS")
                    "reject" -> HistoryLine(ModuleText.s(R.string.mod_pc_rejected_by, who, why ?: "—"), null, at, "FAIL")
                    "expire" -> HistoryLine(ModuleText.s(R.string.mod_rec_hist_expired, value), null, at, null)
                    "withdraw" -> HistoryLine(ModuleText.s(R.string.mod_rec_hist_withdrawn, value), why?.let(::whyWithdrawn), at, null)
                    else -> null
                }
            }
            val more = p.get("historyMore").num()?.toInt() ?: 0
            return if (more > 0 && lines.isNotEmpty()) lines + HistoryLine(ModuleText.s(R.string.mod_rec_hist_more, more), null, null, null) else lines
        }

        fun from(rec: JsonObject): PpclRecordDetail {
            val readings = rec.arr("parameterResults")
            val sets = rec.arr("setResults")
            val bySet = readings.groupBy { it.jsonText("setId") ?: "main" }
            val order = sets.mapNotNull { it.jsonText("setId") } + bySet.keys
            val sections = order.distinct().mapNotNull { id ->
                val rows = bySet[id] ?: return@mapNotNull null
                val set = sets.firstOrNull { it.jsonText("setId") == id }
                Section(
                    name = set?.jsonText("setName") ?: rows.first().jsonText("setName") ?: ModuleText.s(R.string.mod_rec_readings),
                    status = set?.jsonText("overallStatus"),
                    signedBy = set?.jsonText("filledBy"),
                    readings = rows.map { p ->
                        val ov = p.get("limitOverride")?.takeIf { it.isJsonObject }?.asJsonObject
                        val samples = p.get("samples")?.takeIf { it.isJsonArray }?.asJsonArray
                            ?.mapNotNull { it.num() }?.takeIf { it.isNotEmpty() }
                        Reading(
                            label = p.jsonText("label") ?: p.jsonText("paramId") ?: ModuleText.s(R.string.mod_rec_reading),
                            value = valueOf(p),
                            limits = limitsOf(p),
                            status = p.jsonText("status"),
                            samples = samples?.let { l -> ModuleText.s(R.string.mod_rec_samples, l.joinToString(" · ") { n(it) }) },
                            outOfLimits = ov?.takeIf { it.jsonText("approved") == "true" }?.let { o ->
                                listOfNotNull(
                                    ModuleText.s(R.string.mod_rec_out_of_limits),
                                    (o.jsonText("approvedByDisplayName") ?: o.jsonText("approvedByUsername"))?.let { ModuleText.s(R.string.mod_rec_approved_by, it) },
                                    o.jsonText("reason")?.let { "- $it" },
                                ).joinToString(" ")
                            },
                            special = p.jsonText("isSpecialCharacteristic") == "true",
                            comment = p.jsonText("comment"),
                            history = historyOf(p),
                        )
                    },
                )
            }
            val voided = rec.jsonText("voided") == "true"
            val header = listOfNotNull(
                rec.jsonText("productionLineName")?.let { ModuleText.s(R.string.mod_rec_h_line) to it },
                rec.jsonText("hierarchy.productName")?.let { ModuleText.s(R.string.mod_rec_h_product) to it },
                rec.jsonText("batchOrLotNumber")?.let { ModuleText.s(R.string.mod_rec_h_lot) to it },
                rec.jsonText("shift")?.let { ModuleText.s(R.string.mod_rec_h_shift) to it },
                ModuleShift.recordTime(rec)?.let { ModuleText.s(R.string.mod_rec_h_completed) to it.replace('T', ' ').take(16) },
                rec.jsonText("filledBy")?.let { ModuleText.s(R.string.mod_rec_h_filled_by) to it },
                rec.jsonText("registeredBy")?.takeIf { it != rec.jsonText("filledBy") }?.let { ModuleText.s(R.string.mod_rec_h_registered_by) to it },
                rec.jsonText("notes")?.let { ModuleText.s(R.string.mod_rec_h_notes) to it },
                rec.jsonText("correctiveAction")?.let { ModuleText.s(R.string.mod_rec_h_corrective) to it },
                if (voided) ModuleText.s(R.string.mod_rec_h_voided) to (rec.jsonText("voidReason") ?: ModuleText.s(R.string.mod_rec_yes)) else null,
            )
            return PpclRecordDetail(
                title = rec.jsonText("hierarchy.processName") ?: rec.jsonText("processName") ?: ModuleText.s(R.string.mod_checklist),
                subtitle = rec.jsonText("recordNumber"),
                status = rec.jsonText("overallStatus")?.uppercase(),
                voided = voided,
                header = header,
                sections = sections,
            )
        }
    }
}
