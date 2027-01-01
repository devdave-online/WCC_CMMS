# CA-28: R8 rules for the release / benchmark builds.
#
# Gson maps JSON by Kotlin property NAME - the DTOs carry no @SerializedName (0 in src/main) - so R8 must
# not rename or remove their fields. Every type Gson reads or writes lives in data.remote.models:
# the server's answers, the request bodies, and the queued actions the outbox stores as JSON
# (pending_ticket_op.payloadJson, replayed with fromJson in SyncCoordinator / StockMutationHelper).
# Renaming those fields would scramble requests, parse answers as empty, and make every queued
# action unreadable after an update - exactly the data loss CA-04 exists to prevent.
-keep class com.example.wcc_companion_app.data.remote.models.** { *; }

# Generic answers (WccApiResponse<List<TicketDto>> ...) need the generic signatures; Retrofit and Gson
# ship these rules themselves, repeated here so the intent survives a library change.
-keepattributes Signature, InnerClasses, EnclosingMethod, *Annotation*
