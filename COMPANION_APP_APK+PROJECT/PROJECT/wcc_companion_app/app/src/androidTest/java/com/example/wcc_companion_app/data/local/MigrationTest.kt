package com.example.wcc_companion_app.data.local

import android.content.Context
import android.database.sqlite.SQLiteDatabase
import androidx.room.Room
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import kotlinx.coroutines.flow.first
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/**
 * CA-04 - David 2026-10-20: "make sure that data is never lost". Until v5 an app update that
 * changed the database wiped it - queued, unsent work included.
 *
 * This builds a REAL v4 database from the exported schema (app/schemas/.../4.json - the exact
 * CREATE statements Room used for v4), queues work in every v4 state, then opens it with the
 * app's Room builder and migrations. Room runs MIGRATION_4_5 and validates the result against
 * the v5 entities itself (it throws if a column, type or index is off). Then: nothing lost.
 *
 * (Room's MigrationTestHelper is not used: its schema parser needs kotlinx-serialization 1.8,
 * and the test APK is pinned to the app's 1.7.3.)
 */
@RunWith(AndroidJUnit4::class)
class MigrationTest {

    private val name = "ca04-migration-test.db"
    private val newest = Migrations.ALL.last().endVersion
    private lateinit var ctx: Context

    @Before fun setUp() {
        ctx = InstrumentationRegistry.getInstrumentation().targetContext
        ctx.deleteDatabase(name)
    }

    @After fun tearDown() {
        ctx.deleteDatabase(name)
    }

    /** A database exactly as Room created [version] (createSql of every table and index, + room_master_table). */
    private fun createFromSchema(version: Int): SQLiteDatabase {
        val json = InstrumentationRegistry.getInstrumentation().context.assets
            .open("com.example.wcc_companion_app.data.local.WccDatabase/$version.json")
            .bufferedReader().use { it.readText() }
        val database = JSONObject(json).getJSONObject("database")
        assertEquals(version, database.getInt("version"))
        val raw = SQLiteDatabase.openOrCreateDatabase(ctx.getDatabasePath(name), null)
        val entities = database.getJSONArray("entities")
        for (i in 0 until entities.length()) {
            val e = entities.getJSONObject(i)
            val table = e.getString("tableName")
            raw.execSQL(e.getString("createSql").replace("\${TABLE_NAME}", table))
            val indices = e.optJSONArray("indices")
            if (indices != null) for (j in 0 until indices.length()) {
                raw.execSQL(indices.getJSONObject(j).getString("createSql").replace("\${TABLE_NAME}", table))
            }
        }
        val setup = database.getJSONArray("setupQueries")
        for (i in 0 until setup.length()) raw.execSQL(setup.getString(i))
        raw.version = version
        return raw
    }

    /** The v4 database exactly as Room created it (createSql of every table and index, + room_master_table). */
    private fun createV4() {
        val json = InstrumentationRegistry.getInstrumentation().context.assets
            .open("com.example.wcc_companion_app.data.local.WccDatabase/4.json")
            .bufferedReader().use { it.readText() }
        val database = JSONObject(json).getJSONObject("database")
        assertEquals(4, database.getInt("version"))
        val raw = SQLiteDatabase.openOrCreateDatabase(ctx.getDatabasePath(name), null)
        val entities = database.getJSONArray("entities")
        for (i in 0 until entities.length()) {
            val e = entities.getJSONObject(i)
            val table = e.getString("tableName")
            raw.execSQL(e.getString("createSql").replace("\${TABLE_NAME}", table))
            val indices = e.optJSONArray("indices")
            if (indices != null) for (j in 0 until indices.length()) {
                raw.execSQL(indices.getJSONObject(j).getString("createSql").replace("\${TABLE_NAME}", table))
            }
        }
        val setup = database.getJSONArray("setupQueries")
        for (i in 0 until setup.length()) raw.execSQL(setup.getString(i))
        raw.version = 4

        fun op(id: String, status: String) = raw.execSQL(
            "INSERT INTO pending_ticket_op (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus) " +
                "VALUES ('$id', 'OT-1', 'TAKEOVER', '{\"ticket_id\":\"OT-1\",\"tech_name\":\"$id\"}', 1000, 2, 'old error', '$status', 'OPEN')"
        )
        op("op-pending", "PENDING")
        op("op-failed", "FAILED")
        op("op-conflict", "CONFLICT")      // v4 parked these unsent
        op("op-inflight", "IN_FLIGHT")     // v4 left these stuck forever
        raw.execSQL(
            "INSERT INTO pending_media (mediaId, parentType, parentId, parentKey, localPath, mimeType, caption, createdAt, retryCount, lastError, status, remoteUrl) " +
                "VALUES ('m-1', 'TICKET', 'OT-1', 'TICKET:OT-1', '/data/evidence/m-1.jpg', 'image/jpeg', 'bearing', 1000, 0, NULL, 'IN_FLIGHT', NULL)"
        )
        raw.close()
    }

    @Test
    fun queuedWorkSurvivesTheUpgradeFrom4To5() {
        createV4()

        // the same builder options as DatabaseModule - no destructive fallback from 4
        val db = Room.databaseBuilder(ctx, WccDatabase::class.java, name)
            .addMigrations(*Migrations.ALL)
            .fallbackToDestructiveMigrationFrom(true, 1, 2, 3)
            .fallbackToDestructiveMigrationOnDowngrade(true)
            .build()
        val sql = db.openHelper.writableDatabase      // opening runs the migration + Room's schema validation
        assertEquals(newest, sql.version)               // every step from 4 on (CA-30 v6, CA-21 v7, CA-39 v8, CA-40 v9, CA-73 v10, CA-107 v11)

        val ops = mutableMapOf<String, String>()
        sql.query("SELECT opId, status, payloadJson, retryCount, owner, madeAtServer, acknowledgedAt FROM pending_ticket_op").use { c ->
            while (c.moveToNext()) {
                val id = c.getString(0)
                ops[id] = c.getString(1)
                assertEquals("payload kept for $id", "{\"ticket_id\":\"OT-1\",\"tech_name\":\"$id\"}", c.getString(2))
                assertEquals("retry count kept for $id", 2, c.getInt(3))
                assertTrue("no owner yet - the next sign-in claims it", c.isNull(4))
                assertTrue(c.isNull(5))
                assertTrue(c.isNull(6))
            }
        }
        assertEquals(
            "every queued action survives; parked conflicts and stuck sends are back in the queue",
            mapOf("op-pending" to "PENDING", "op-failed" to "FAILED", "op-conflict" to "PENDING", "op-inflight" to "PENDING"),
            ops
        )

        sql.query("SELECT mediaId, status, localPath, caption, owner FROM pending_media").use { c ->
            assertEquals(1, c.count)
            c.moveToFirst()
            assertEquals("m-1", c.getString(0))
            assertEquals("PENDING", c.getString(1))
            assertEquals("/data/evidence/m-1.jpg", c.getString(2))
            assertEquals("bearing", c.getString(3))
            assertTrue(c.isNull(4))
        }

        // and the owner claim the first sign-in does (PendingOpDao.claimUnowned) reaches them all
        sql.execSQL("UPDATE pending_ticket_op SET owner = 'technician001' WHERE owner IS NULL")
        sql.query("SELECT COUNT(*) FROM pending_ticket_op WHERE owner = 'technician001'").use { c ->
            c.moveToFirst(); assertEquals(4, c.getInt(0))
        }
        db.close()
    }

    @Test
    fun queuedWorkAndTheMachineCacheSurviveTheUpgradeFrom5To6() {
        val raw = createFromSchema(5)
        raw.execSQL(
            "INSERT INTO pending_ticket_op (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus, owner, madeAtServer, acknowledgedAt) " +
                "VALUES ('op-5', 'OT-9', 'TAKEOVER', '{\"ticket_id\":\"OT-9\"}', 1000, 1, NULL, 'PENDING', 'OPEN', 'technician001', 2000, NULL)"
        )
        raw.execSQL(
            "INSERT INTO local_equipment (equipId, assetUuid, equipName, category, criticality, equipmentType, oemBrand, oemModel, oemSerial, plantName, lineName, stationName, cachedAt) " +
                "VALUES (7, 'DEV000007', 'Press 7', NULL, 'A', NULL, NULL, NULL, NULL, 'DEV Plant 1', 'Line 1', NULL, 3000)"
        )
        raw.close()

        val db = Room.databaseBuilder(ctx, WccDatabase::class.java, name)
            .addMigrations(*Migrations.ALL)
            .fallbackToDestructiveMigrationFrom(true, 1, 2, 3)
            .fallbackToDestructiveMigrationOnDowngrade(true)
            .build()
        val sql = db.openHelper.writableDatabase      // runs MIGRATION_5_6 .. MIGRATION_7_8 + Room's schema validation
        assertEquals(newest, sql.version)
        sql.query("SELECT opId, status, owner, payloadJson FROM pending_ticket_op").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("op-5", c.getString(0)); assertEquals("PENDING", c.getString(1))
            assertEquals("technician001", c.getString(2)); assertEquals("{\"ticket_id\":\"OT-9\"}", c.getString(3))
        }
        sql.query("SELECT equipName, lineName, startLimitEffective, lastCloseTicket, lastCloseAt FROM local_equipment WHERE equipId = 7").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("Press 7", c.getString(0)); assertEquals("Line 1", c.getString(1))
            assertTrue(c.isNull(2)); assertTrue(c.isNull(3)); assertTrue(c.isNull(4))   // filled by the next equipment pull
        }
        db.close()
    }

    /** CA-21: v7 adds the phone's copy of PPR WorkBlocks; queued work and the caches come through untouched. */
    @Test
    fun queuedWorkSurvivesTheUpgradeFrom6To7AndTheBlockCopyWorks() {
        val raw = createFromSchema(6)
        raw.execSQL(
            "INSERT INTO pending_ticket_op (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus, owner, madeAtServer, acknowledgedAt) " +
                "VALUES ('op-6', 'wo:12', 'WO_START', '{\"wo_id\":12}', 1000, 0, NULL, 'FAILED', 'Scheduled', 'technician001', 2000, NULL)"
        )
        raw.execSQL(
            "INSERT INTO local_equipment (equipId, assetUuid, equipName, category, criticality, equipmentType, oemBrand, oemModel, oemSerial, plantName, lineName, stationName, cachedAt, startLimitEffective, lastCloseTicket, lastCloseAt) " +
                "VALUES (7, 'DEV000007', 'Press 7', NULL, 'A', NULL, NULL, NULL, NULL, 'DEV Plant 1', 'Line 1', NULL, 3000, '2026-10-21 06:00:00', 'OT-1', '2026-10-21 07:00:00')"
        )
        raw.close()

        val db = Room.databaseBuilder(ctx, WccDatabase::class.java, name)
            .addMigrations(*Migrations.ALL)
            .fallbackToDestructiveMigrationFrom(true, 1, 2, 3)
            .fallbackToDestructiveMigrationOnDowngrade(true)
            .build()
        val sql = db.openHelper.writableDatabase      // runs MIGRATION_6_7, MIGRATION_7_8 + Room's v9 schema validation
        assertEquals(newest, sql.version)
        sql.query("SELECT opId, status, owner, payloadJson FROM pending_ticket_op").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("op-6", c.getString(0)); assertEquals("FAILED", c.getString(1))
            assertEquals("technician001", c.getString(2)); assertEquals("{\"wo_id\":12}", c.getString(3))
        }
        sql.query("SELECT equipName, startLimitEffective, lastCloseTicket FROM local_equipment WHERE equipId = 7").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("Press 7", c.getString(0)); assertEquals("2026-10-21 06:00:00", c.getString(1)); assertEquals("OT-1", c.getString(2))
        }
        kotlinx.coroutines.runBlocking {
            val dao = db.workBlockDao()
            dao.upsert(com.example.wcc_companion_app.data.local.entity.LocalWorkBlockEntity(
                logId = "log_1", lineId = "line_1", shiftId = "shift_am", businessDate = "2026-10-22", status = "open", logJson = "{\"id\":\"log_1\"}"))
            assertEquals(listOf("log_1"), dao.getShift("line_1", "shift_am", "2026-10-22").map { it.logId })
        }
        db.close()
    }

    /** CA-39: v8 marks placeholder machines; every cached machine comes through as a real one until the next pull says otherwise. */
    @Test
    fun theMachineCacheSurvivesTheUpgradeFrom7To8AsRealMachines() {
        val raw = createFromSchema(7)
        raw.execSQL(
            "INSERT INTO pending_ticket_op (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus, owner, madeAtServer, acknowledgedAt) " +
                "VALUES ('op-7', 'OT-3', 'TAKEOVER', '{\"ticket_id\":\"OT-3\"}', 1000, 0, NULL, 'PENDING', 'OPEN', 'technician001', 2000, NULL)"
        )
        raw.execSQL(
            "INSERT INTO local_equipment (equipId, assetUuid, equipName, category, criticality, equipmentType, oemBrand, oemModel, oemSerial, plantName, lineName, stationName, cachedAt, startLimitEffective, lastCloseTicket, lastCloseAt) " +
                "VALUES (7, 'DEV000007', 'Press 7', NULL, 'A', NULL, NULL, NULL, NULL, 'DEV Plant 1', 'Line 1', NULL, 3000, NULL, 'OT-1', NULL)"
        )
        raw.close()

        val db = Room.databaseBuilder(ctx, WccDatabase::class.java, name)
            .addMigrations(*Migrations.ALL)
            .fallbackToDestructiveMigrationFrom(true, 1, 2, 3)
            .fallbackToDestructiveMigrationOnDowngrade(true)
            .build()
        val sql = db.openHelper.writableDatabase      // runs MIGRATION_7_8 + Room's v9 schema validation
        assertEquals(newest, sql.version)
        sql.query("SELECT opId, status, payloadJson FROM pending_ticket_op").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("op-7", c.getString(0)); assertEquals("PENDING", c.getString(1)); assertEquals("{\"ticket_id\":\"OT-3\"}", c.getString(2))
        }
        sql.query("SELECT equipName, lastCloseTicket, isPlaceholder FROM local_equipment WHERE equipId = 7").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("Press 7", c.getString(0)); assertEquals("OT-1", c.getString(1)); assertEquals(0, c.getInt(2))
        }
        kotlinx.coroutines.runBlocking {
            val dao = db.equipmentDao()
            assertEquals(false, dao.observeAll().first().single().isPlaceholder)
        }
        db.close()
    }

    /** CA-40: v9 adds the "not in the list" person-in-charge flag; cached tickets come through unflagged until the next pull. */
    @Test
    fun theTicketCopySurvivesTheUpgradeFrom8To9Unflagged() {
        val raw = createFromSchema(8)
        raw.execSQL(
            "INSERT INTO local_ticket (ticketId, equipId, reportDate, reportTime, announcedBy, pic, faultDesc, priority, status, createdAt, closedAt, closedBy, syncState, baseServerStatus, conflictMessage, updatedLocallyAt, lastServerAt) " +
                "VALUES ('TK-8', 7, '2026-10-28', '08:00:00', 'Operator 001', 'Jane Doe', 'leak', 'High', 'IN_PROGRESS', NULL, NULL, NULL, 'DIRTY', 'OPEN', NULL, 1000, 900)"
        )
        raw.execSQL(
            "INSERT INTO pending_ticket_op (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus, owner, madeAtServer, acknowledgedAt) " +
                "VALUES ('op-8', 'TK-8', 'TAKEOVER', '{\"ticket_id\":\"TK-8\"}', 1000, 0, NULL, 'PENDING', 'OPEN', 'technician001', 2000, NULL)"
        )
        raw.close()

        val db = Room.databaseBuilder(ctx, WccDatabase::class.java, name)
            .addMigrations(*Migrations.ALL)
            .fallbackToDestructiveMigrationFrom(true, 1, 2, 3)
            .fallbackToDestructiveMigrationOnDowngrade(true)
            .build()
        val sql = db.openHelper.writableDatabase      // runs MIGRATION_8_9 + Room's v9 schema validation
        assertEquals(newest, sql.version)
        sql.query("SELECT opId, status, payloadJson FROM pending_ticket_op").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("op-8", c.getString(0)); assertEquals("PENDING", c.getString(1)); assertEquals("{\"ticket_id\":\"TK-8\"}", c.getString(2))
        }
        sql.query("SELECT pic, status, syncState, baseServerStatus, picUnlisted FROM local_ticket WHERE ticketId = 'TK-8'").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("Jane Doe", c.getString(0)); assertEquals("IN_PROGRESS", c.getString(1))
            assertEquals("the unsent change stays unsent", "DIRTY", c.getString(2)); assertEquals("OPEN", c.getString(3))
            assertEquals(0, c.getInt(4))
        }
        db.close()
    }

    /** CA-107: v11 adds the safety note; a work order started offline keeps its unsent change, and its queue. */
    @Test
    fun aWorkOrderSurvivesTheUpgradeFrom10To11() {
        val raw = createFromSchema(10)
        raw.execSQL(
            "INSERT INTO local_work_order (woId, title, status, scheduledDate, startedAt, checklistData, syncState, baseServerStatus, updatedLocallyAt) " +
                "VALUES (5185, 'Monthly check', 'In Progress', '2026-12-24', '2026-12-24 08:00:00', '[]', 'DIRTY', 'Scheduled', 1000)"
        )
        raw.execSQL(
            "INSERT INTO pending_ticket_op (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus, owner, madeAtServer, acknowledgedAt) " +
                "VALUES ('op-10', 'wo:5185', 'WO_START', '{\"action\":\"start\",\"wo_id\":5185}', 1000, 0, NULL, 'PENDING', 'Scheduled', 'technician001', 2000, NULL)"
        )
        raw.close()

        val db = Room.databaseBuilder(ctx, WccDatabase::class.java, name)
            .addMigrations(*Migrations.ALL)
            .fallbackToDestructiveMigrationFrom(true, 1, 2, 3)
            .fallbackToDestructiveMigrationOnDowngrade(true)
            .build()
        val sql = db.openHelper.writableDatabase      // runs MIGRATION_10_11 + Room's schema validation
        assertEquals(newest, sql.version)
        sql.query("SELECT status, syncState, safetyNote, coveredByWoId FROM local_work_order WHERE woId = 5185").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("In Progress", c.getString(0)); assertEquals("DIRTY", c.getString(1))
            assertEquals(true, c.isNull(2)); assertEquals(true, c.isNull(3))
        }
        sql.query("SELECT opId, status FROM pending_ticket_op").use { c ->
            assertEquals(1, c.count); c.moveToFirst()
            assertEquals("op-10", c.getString(0)); assertEquals("PENDING", c.getString(1))
        }
        db.close()
    }
}
