package com.example.wcc_companion_app.data.local.entity

import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

/**
 * CA-21: a PPR WorkBlock as the server last answered it - the whole `log` object (WORKBLOCK_API.md 3.2), kept as the
 * server's JSON so every hour can be sent back complete (the server replaces a whole hour, R-03). Hours saved on the
 * phone and not sent yet live in the queue (pending_ticket_op, key "wb:<id>"), not here: this is the server's word.
 */
@Entity(
    tableName = "local_workblock",
    indices = [Index(value = ["lineId", "shiftId", "businessDate"]), Index("status")]
)
data class LocalWorkBlockEntity(
    @PrimaryKey val logId: String,
    val lineId: String,
    val shiftId: String,
    /** "Y-m-d" */
    val businessDate: String,
    /** open | closed | voided */
    val status: String,
    val logJson: String,
    val fetchedAt: Long = System.currentTimeMillis(),
)
