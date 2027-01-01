package com.example.wcc_companion_app.data.repository

import android.content.Context
import android.net.Uri
import com.example.wcc_companion_app.data.local.dao.PendingMediaDao
import com.example.wcc_companion_app.data.local.entity.PendingMediaEntity
import dagger.hilt.android.qualifiers.ApplicationContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.withContext
import java.io.File
import java.util.UUID
import javax.inject.Inject
import javax.inject.Singleton

@Singleton
class EvidenceRepository @Inject constructor(
    @ApplicationContext private val context: Context,
    private val mediaDao: PendingMediaDao,
    private val authRepository: AuthRepository,
) {
    fun observeForTicket(ticketId: String): Flow<List<PendingMediaEntity>> =
        mediaDao.observeForParent(parentKey("TICKET", ticketId))

    fun observeForWorkOrder(woId: Int): Flow<List<PendingMediaEntity>> =
        mediaDao.observeForParent(parentKey("WO", woId.toString()))

    /** CA-22: the photos of a PPCL checklist (parent type PPCL, its record id) - uploaded once the record is registered. */
    fun observeForPpcl(recordId: String): Flow<List<PendingMediaEntity>> =
        mediaDao.observeForParent(parentKey(PPCL, recordId))

    /** CA-22: the checklist's record is on the server - its photos join the queue. */
    suspend fun releaseHeldPpcl(recordId: String): Int = mediaDao.releaseHeld(parentKey(PPCL, recordId))

    /** CA-22: a thrown-away checklist takes its photos (and their files) with it. */
    suspend fun deleteForPpcl(recordId: String) {
        mediaDao.getForParent(parentKey(PPCL, recordId)).forEach { deleteLocal(it.mediaId) }
    }

    /** CA-04: per owner - a photo is uploaded only under the account that took it. */
    fun observePendingCount(owner: String): Flow<Int> = mediaDao.observePendingCount(owner)

    suspend fun getPendingOrdered(owner: String): List<PendingMediaEntity> = mediaDao.getPendingOrdered(owner)

    /**
     * Copy a content URI (camera / gallery) into app-private evidence storage and queue upload.
     */
    suspend fun enqueueFromUri(
        parentType: String,
        parentId: String,
        uri: Uri,
        mimeType: String = "image/jpeg",
        caption: String? = null,
        /** CA-22: kept with a checklist draft (HELD) until its record is registered - not queued work yet */
        held: Boolean = false,
    ): PendingMediaEntity = withContext(Dispatchers.IO) {
        val dir = File(context.filesDir, "evidence").apply { mkdirs() }
        val mediaId = UUID.randomUUID().toString()
        val resolvedMime = context.contentResolver.getType(uri) ?: mimeType
        val ext = when {
            resolvedMime.contains("png") -> "png"
            resolvedMime.contains("webp") -> "webp"
            resolvedMime.contains("gif") -> "gif"
            else -> "jpg"
        }
        val dest = File(dir, "$mediaId.$ext")

        // Gallery / FileProvider URIs need an open grant; openInputStream uses the
        // temporary read permission from GetContent / TakePicture.
        val input = try {
            context.contentResolver.openInputStream(uri)
        } catch (e: SecurityException) {
            error("No permission to read image: ${e.message}")
        } ?: error("Could not read image stream for $uri")

        input.use { stream ->
            dest.outputStream().use { output ->
                val n = stream.copyTo(output)
                if (n <= 0L) error("Image stream was empty")
            }
        }
        if (!dest.exists() || dest.length() <= 0L) {
            error("Failed to write evidence file")
        }
        // CA-68: a camera photo was sent as the camera saved it (several MB; PPCL refuses over 8 MB, and it crawled on
        // weak plant wifi). A JPEG is kept at most ~2560 px on its long side, quality 85, the right way up.
        val before = dest.length()
        if (ext == "jpg" && runCatching { EvidencePhotoShrink.shrink(dest) }.getOrDefault(false)) {
            android.util.Log.i("WccEvidence", "Shrunk $mediaId from $before to ${dest.length()} bytes")
        }

        val row = PendingMediaEntity(
            mediaId = mediaId,
            parentType = parentType.uppercase(),
            parentId = parentId,
            parentKey = parentKey(parentType, parentId),
            localPath = dest.absolutePath,
            mimeType = resolvedMime,
            caption = caption,
            status = if (held) "HELD" else "PENDING",
            owner = com.example.wcc_companion_app.data.sync.QueueClock.ownerOf(authRepository.signedInUser()),
        )
        mediaDao.insert(row)
        android.util.Log.i("WccEvidence", "Queued $mediaId for $parentType:$parentId (${dest.length()} bytes)")
        row
    }

    suspend fun markUploaded(mediaId: String, remoteUrl: String?) {
        mediaDao.updateStatus(mediaId, "UPLOADED", remoteUrl = remoteUrl)
        // CA-100 (Redmi walk-through, 12 Dec): the row went but the photo file stayed in app storage for good - every
        // photo ever sent (up to ~1 MB each) piled up on the phone. The file goes with its row now.
        deleteLocal(mediaId)
    }

    /**
     * CA-100: files left by builds before the fix - a photo file with no row (sent, or thrown away mid-copy) and older
     * than an hour (a file being copied in right now has no row yet). Returns how many were removed.
     */
    suspend fun sweepOrphanFiles(nowMs: Long = System.currentTimeMillis()): Int = withContext(Dispatchers.IO) {
        val files = File(context.filesDir, "evidence").listFiles()?.filter { it.isFile }.orEmpty()
        if (files.isEmpty()) return@withContext 0
        val known = mediaDao.allIds().toSet()
        val stale = EvidenceFiles.stale(files.map { it.name to it.lastModified() }, known, nowMs).toSet()
        files.count { it.name in stale && it.delete() }
    }

    suspend fun markFailed(mediaId: String, error: String) {
        mediaDao.updateStatus(mediaId, "FAILED", error = error, retryInc = 1)
    }

    /** CA-41: refused for good (the server's reason kept) - not sent again by itself; the outbox offers Send again / Remove. */
    suspend fun markRefused(mediaId: String, error: String) {
        mediaDao.updateStatus(mediaId, "REFUSED", error = error, retryInc = 1)
    }

    fun observeRefusedCount(owner: String): Flow<Int> = mediaDao.observeRefusedCount(owner)

    /** The person sends a refused photo again (the reason may have gone: the ticket came back, a right was granted). */
    suspend fun sendAgain(mediaId: String) {
        mediaDao.updateStatus(mediaId, "PENDING")
    }

    suspend fun markInFlight(mediaId: String) {
        mediaDao.updateStatus(mediaId, "IN_FLIGHT")
    }

    suspend fun deleteLocal(mediaId: String) {
        File(context.filesDir, "evidence").listFiles()
            ?.filter { it.name.startsWith(mediaId) }
            ?.forEach { it.delete() }
        mediaDao.delete(mediaId)
    }

    // (CA-04) No clearAll any more: signing out used to delete every queued photo and its file.
    // Unsent photos now stay, with their files, until their owner signs in again and they upload.

    companion object {
        fun parentKey(type: String, id: String): String = "${type.uppercase()}:$id"
        /** CA-22: a PPCL record's photo */
        const val PPCL = "PPCL"
    }
}
