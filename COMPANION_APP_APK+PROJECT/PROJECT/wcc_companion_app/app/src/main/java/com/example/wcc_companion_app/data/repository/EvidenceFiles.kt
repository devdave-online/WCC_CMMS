package com.example.wcc_companion_app.data.repository

/** CA-100: which photo files in app storage no longer belong to anything (pure, so a unit test can drive it). */
object EvidenceFiles {
    const val MIN_AGE_MS = 60 * 60 * 1000L

    /** A photo file is named "<mediaId>.<ext>" (or "<mediaId>.<ext>.shrink" mid-shrink); its row decides if it stays. */
    fun mediaIdOf(fileName: String): String = fileName.substringBefore('.')

    /** Names of files with no row that are at least [minAgeMs] old. */
    fun stale(files: List<Pair<String, Long>>, knownIds: Set<String>, nowMs: Long, minAgeMs: Long = MIN_AGE_MS): List<String> =
        files.filter { (name, modified) -> mediaIdOf(name) !in knownIds && nowMs - modified >= minAgeMs }.map { it.first }
}
