# The agent briefing

WCC ships with a briefing for AI agents, because a site that changes WCC is strongly advised to work with one: `AGENTS.md`
and `ai_agent.ini` in the root, the folder `_ai_ctxt/`, and `docs/MERGE_GUIDE.md`. `_ai_ctxt/README.md` lists the files.
`llms.txt` is the only part the web server serves: it tells a program with an account how to use the REST API.

## Keeping it true

| Part | Kept current by |
|---|---|
| `_ai_ctxt/context.json`, `_ai_ctxt/RULES_INDEX.md`, the table list in `_ai_ctxt/DATA_MODEL.md` | `php _ai_ctxt/generate-context.php`, after a change to `schema.sql`, `inc/`, the permissions, the languages or the REST router |
| everything else | whoever changes what it describes, in the same change |

`_audit/verify_ai_briefing.php` holds it to the code (a development gate, not in the package). It fails when a generated
part is out of date, when the briefing names a file, table, permission, setting or REST resource that does not exist or
does not ship, and when it holds something that belongs to one installation.

Rules for writing it:

- **No counts and no dates in the hand-written files.** They go stale; `context.json` has the counts.
- **Nothing of a site:** no plant's names, addresses, printers or data, and nothing from a developer's machine.
- **Point, do not copy.** This guide has the detail. The briefing says what to look at and which mistakes are easy.
- **No product names of agents.** Any agent must be able to use it.

`GET /api/v1/ai-context` returns the same files to a program with the permission `manage_settings`.
