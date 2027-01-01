package com.example.wcc_companion_app.ui.modules

import com.example.wcc_companion_app.R
import java.io.File
import java.util.Locale

/**
 * CA-17: unit tests read the module card texts in English from the generated res/values/strings.xml
 * (the same file the app ships), matched to R.string ids by name - so the tests keep asserting the
 * real English wording, and a key missing from the strings fails loudly.
 */
object EnglishModuleText {

    private fun unescape(s: String) = s
        .replace("\\'", "'").replace("\\\"", "\"").replace("\\n", "\n")
        .replace("&lt;", "<").replace("&gt;", ">").replace("&amp;", "&")

    private val byId: Map<Int, String> by lazy {
        val xml = File("src/main/res/values/strings.xml").readText(Charsets.UTF_8)   // unit tests run in app/
        val byName = Regex("<string name=\"([^\"]+)\">(.*?)</string>").findAll(xml)
            .associate { it.groupValues[1] to unescape(it.groupValues[2]) }
        R.string::class.java.fields.mapNotNull { f -> byName[f.name]?.let { f.getInt(null) to it } }.toMap()
    }

    fun install() = ModuleText.install { id, args ->
        val text = byId[id] ?: error("no English text for string id $id")
        if (args.isEmpty()) text else String.format(Locale.ROOT, text, *args)
    }
}
