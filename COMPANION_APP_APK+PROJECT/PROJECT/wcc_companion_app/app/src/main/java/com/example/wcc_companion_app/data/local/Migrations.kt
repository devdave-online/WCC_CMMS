package com.example.wcc_companion_app.data.local

import androidx.room.migration.Migration
import androidx.sqlite.db.SupportSQLiteDatabase

/**
 * Database upgrades. Until v5 the app wiped the whole database on every version change -
 * queued, unsent work included (companion CA-04). Every new version now needs a migration here
 * and a schema in app/schemas, proven by MigrationTest on a device.
 */
object Migrations {

    /** v4 -> v5: owner + made-at time on queued work; "conflict" rows go back to the queue. */
    val MIGRATION_4_5 = object : Migration(4, 5) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL("ALTER TABLE `pending_ticket_op` ADD COLUMN `owner` TEXT")
            db.execSQL("ALTER TABLE `pending_ticket_op` ADD COLUMN `madeAtServer` INTEGER")
            db.execSQL("ALTER TABLE `pending_ticket_op` ADD COLUMN `acknowledgedAt` INTEGER")
            db.execSQL("CREATE INDEX IF NOT EXISTS `index_pending_ticket_op_owner` ON `pending_ticket_op` (`owner`)")
            // v4 parked "conflicts" without sending them and lost sends interrupted mid-flight;
            // under "keep both" they are all sent again and the server decides
            db.execSQL("UPDATE `pending_ticket_op` SET `status` = 'PENDING' WHERE `status` IN ('CONFLICT', 'IN_FLIGHT')")
            db.execSQL("ALTER TABLE `pending_media` ADD COLUMN `owner` TEXT")
            db.execSQL("UPDATE `pending_media` SET `status` = 'PENDING' WHERE `status` = 'IN_FLIGHT'")
        }
    }

    /** v5 -> v6 (CA-30): the machine's start limit and latest close on the equipment cache. */
    val MIGRATION_5_6 = object : Migration(5, 6) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL("ALTER TABLE `local_equipment` ADD COLUMN `startLimitEffective` TEXT")
            db.execSQL("ALTER TABLE `local_equipment` ADD COLUMN `lastCloseTicket` TEXT")
            db.execSQL("ALTER TABLE `local_equipment` ADD COLUMN `lastCloseAt` TEXT")
        }
    }

    /** v6 -> v7 (CA-21): the phone's copy of PPR WorkBlocks (a new table; nothing existing changes). */
    val MIGRATION_6_7 = object : Migration(6, 7) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL(
                "CREATE TABLE IF NOT EXISTS `local_workblock` (`logId` TEXT NOT NULL, `lineId` TEXT NOT NULL, " +
                    "`shiftId` TEXT NOT NULL, `businessDate` TEXT NOT NULL, `status` TEXT NOT NULL, `logJson` TEXT NOT NULL, " +
                    "`fetchedAt` INTEGER NOT NULL, PRIMARY KEY(`logId`))"
            )
            db.execSQL("CREATE INDEX IF NOT EXISTS `index_local_workblock_lineId_shiftId_businessDate` ON `local_workblock` (`lineId`, `shiftId`, `businessDate`)")
            db.execSQL("CREATE INDEX IF NOT EXISTS `index_local_workblock_status` ON `local_workblock` (`status`)")
        }
    }

    /** v7 -> v8 (CA-39): placeholder machines (web DR-06) on the equipment cache; the next pull fills it. */
    val MIGRATION_7_8 = object : Migration(7, 8) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL("ALTER TABLE `local_equipment` ADD COLUMN `isPlaceholder` INTEGER NOT NULL DEFAULT 0")
        }
    }

    /** v8 -> v9 (CA-40): the "not in the list" person-in-charge flag (web OP-69) on the ticket copy; the next pull fills it. */
    val MIGRATION_8_9 = object : Migration(8, 9) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL("ALTER TABLE `local_ticket` ADD COLUMN `picUnlisted` INTEGER NOT NULL DEFAULT 0")
        }
    }

    /** v9 -> v10 (CA-73): the tool's machine (web toolings.linked_equip_id) on the tooling copy; the next pull fills it. */
    val MIGRATION_9_10 = object : Migration(9, 10) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL("ALTER TABLE `local_tooling` ADD COLUMN `linkedEquipId` INTEGER")
        }
    }

    /** v10 -> v11 (CA-107, CA-108): a work order's safety note and the order that covers it; the next pull fills them. */
    val MIGRATION_10_11 = object : Migration(10, 11) {
        override fun migrate(db: SupportSQLiteDatabase) {
            db.execSQL("ALTER TABLE `local_work_order` ADD COLUMN `safetyNote` TEXT")
            db.execSQL("ALTER TABLE `local_work_order` ADD COLUMN `coveredByWoId` INTEGER")
        }
    }

    val ALL = arrayOf(MIGRATION_4_5, MIGRATION_5_6, MIGRATION_6_7, MIGRATION_7_8, MIGRATION_8_9, MIGRATION_9_10, MIGRATION_10_11)
}
