package com.example.wcc_companion_app.ui.modules

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/**
 * CA-17: every shipped language carries every module text, with the same placeholders as English. A
 * translation that drops or renumbers a %1$s crashes String.format on the card (or shows the wrong value),
 * and only in that language - so it is checked here for all of them, from the files the app ships.
 */
class ModuleTranslationsTest {

    private val res = File("src/main/res")                     // unit tests run in app/
    private val placeholder = Regex("%(\\d+\\$)?[sd]")          // %1$s, %2$d and the plain %s / %d some texts use

    private fun strings(dir: File): Map<String, String> =
        Regex("<string name=\"([^\"]+)\">(.*?)</string>").findAll(File(dir, "strings.xml").readText(Charsets.UTF_8))
            .associate { it.groupValues[1] to it.groupValues[2] }

    /** Every text the translation pipeline owns: tools/locale/modules/en.json (mod_* module texts + ui_* chrome, CA-17). */
    private val pipelineKeys by lazy {
        com.google.gson.JsonParser.parseString(File("../tools/locale/modules/en.json").readText(Charsets.UTF_8)).asJsonObject.keySet()
    }
    private val english by lazy { strings(File(res, "values")).filterKeys { it in pipelineKeys } }
    private val locales by lazy {
        res.listFiles { f -> f.isDirectory && f.name.startsWith("values-") && File(f, "strings.xml").exists() }!!.sortedBy { it.name }
    }

    @Test fun theInstrumentSeesTheLanguages() {
        assertTrue("pipeline texts found: ${english.size} of ${pipelineKeys.size}", english.size >= 600 && english.size == pipelineKeys.size)
        assertEquals("shipped languages besides English", 33, locales.size)
    }

    @Test fun everyLanguageHasEveryModuleTextWithTheSamePlaceholders() {
        val problems = mutableListOf<String>()
        for (dir in locales) {
            val tr = strings(dir)
            for ((key, en) in english) {
                val v = tr[key]
                when {
                    v.isNullOrBlank() -> problems += "${dir.name}/$key: missing"
                    placeholder.findAll(v).map { it.value }.sorted().toList() != placeholder.findAll(en).map { it.value }.sorted().toList() ->
                        problems += "${dir.name}/$key: placeholders \"$v\""
                }
            }
        }
        assertTrue(problems.take(20).joinToString("\n"), problems.isEmpty())
    }

    /**
     * 22 Oct: the generator fills a text a language lacks with the English one, so the shipped files alone cannot
     * tell "translated" from "English in German" - the check above passed with 63 texts missing in every language.
     * The pipeline's own language files must hold every text.
     */
    @Test fun everyLanguageFileOfThePipelineHasEveryText() {
        val sources = File("../tools/locale/modules").listFiles { f -> f.name.endsWith(".json") && f.name != "en.json" }!!
        assertEquals("pipeline languages besides English", 33, sources.size)
        val problems = sources.sortedBy { it.name }.mapNotNull { f ->
            val have = com.google.gson.JsonParser.parseString(f.readText(Charsets.UTF_8)).asJsonObject.keySet()
            val missing = pipelineKeys - have
            if (missing.isEmpty()) null else "${f.name}: ${missing.size} missing, e.g. ${missing.take(3)}"
        }
        assertTrue(problems.joinToString("\n"), problems.isEmpty())
    }

    /**
     * 28 Oct: gu.json held 36 "@WEB:<web key>" markers a translation round never resolved - they shipped as literal
     * text ("@WEB:filter.line" where "Line" belongs). No language file may keep one.
     */
    @Test fun noLanguageFileKeepsAnUnresolvedWebMarker() {
        val sources = File("../tools/locale/modules").listFiles { f -> f.name.endsWith(".json") }!!
        val left = sources.sortedBy { it.name }.flatMap { f ->
            com.google.gson.JsonParser.parseString(f.readText(Charsets.UTF_8)).asJsonObject.entrySet()
                .filter { (_, v) -> v.isJsonPrimitive && v.asString.trimStart().startsWith("@WEB:") }
                .map { (k, v) -> "${f.name} $k = ${v.asString}" }
        }
        assertTrue(left.take(5).joinToString("\n"), left.isEmpty())
    }
}
