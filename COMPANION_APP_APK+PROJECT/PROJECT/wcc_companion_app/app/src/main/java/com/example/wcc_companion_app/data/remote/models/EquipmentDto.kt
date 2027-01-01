package com.example.wcc_companion_app.data.remote.models

/**
 * Equipment record from /api/v1/equipment.
 *
 * `asset_uuid` is the scannable asset tag printed on the machine. Values come in two
 * shapes in the live DB: raw GUIDs (e.g. "78cd32d7-341b-…") and uuid_rules-generated
 * tags (e.g. "MCH-0001"), so scan lookups must match it exactly rather than parse it.
 */
data class EquipmentDto(
    val equip_id: Int,
    val asset_uuid: String?,
    val equip_name: String,
    val category: String?,
    val criticality: String?,
    val equipment_type: String?,
    val oem_brand: String?,
    val oem_model: String?,
    val oem_serial: String?,
    val plant_name: String?,
    val line_name: String?,
    val station_name: String?,
    // CA-30 / OP-71 (api/v1 equipment rows, inc/ticket_backfill.php): the machine's override (null = the site's),
    // the limit in force ("none" | "prev_close"), and its latest closed ticket
    val start_limit: String? = null,
    val start_limit_effective: String? = null,
    val last_close: EquipmentLastCloseDto? = null,
    // CA-39 / web DR-06: a placeholder holds a line slot until the real machine arrives (equipment.is_placeholder,
    // the v1 list's SELECT *: 0 / 1). David 28 Oct: "placeholder is still a machine, just not fully registered".
    val is_placeholder: Int? = null,
) {
    /** Not fully registered: shown as a machine, marked (CA-39). */
    val isPlaceholder: Boolean get() = is_placeholder == 1
}

data class EquipmentLastCloseDto(
    val ticket_id: String? = null,
    val closed_at: String? = null,       // 'Y-m-d H:i:s', plant-local
)
