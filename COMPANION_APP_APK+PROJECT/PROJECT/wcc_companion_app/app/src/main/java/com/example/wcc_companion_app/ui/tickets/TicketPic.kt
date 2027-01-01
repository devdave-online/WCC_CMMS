package com.example.wcc_companion_app.ui.tickets

import com.example.wcc_companion_app.R
import com.example.wcc_companion_app.data.remote.models.TicketDto
import com.example.wcc_companion_app.ui.modules.ModuleText

/**
 * CA-40 / web OP-69: a ticket's person in charge as the app shows it. A name the People Pickers don't offer
 * carries the web's own words with it ("Jane Doe (not in the list)"); the name is never changed.
 */
object TicketPic {

    /**
     * The name with the mark in brackets when [unlisted], or null when there is no name. Brackets, not " · ":
     * the take-over and scan lines join their parts with " · " and the mark read as a part of its own.
     */
    fun shown(pic: String?, unlisted: Boolean, mark: String = ModuleText.s(R.string.ui_pic_unlisted)): String? =
        join(pic, unlisted, "($mark)", " ")

    fun shown(ticket: TicketDto, unlisted: Boolean = ticket.picUnlisted): String? = shown(ticket.pic, unlisted)

    /** For a card's facts: the mark on its own line under the name, as the web shows it (WccFactValue). */
    fun fact(pic: String?, unlisted: Boolean, mark: String = ModuleText.s(R.string.ui_pic_unlisted)): String? =
        join(pic, unlisted, mark, "\n")

    fun fact(ticket: TicketDto): String? = fact(ticket.pic, ticket.picUnlisted)

    private fun join(pic: String?, unlisted: Boolean, mark: String, between: String): String? {
        val name = pic?.trim()?.takeIf { it.isNotEmpty() } ?: return null
        return if (unlisted) name + between + mark else name
    }
}
