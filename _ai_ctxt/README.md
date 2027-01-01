# The briefing for AI agents

This folder and `AGENTS.md` in the folder above tell an AI agent (or a new developer) what WCC is, how it is built and
how to change it safely. It ships with WCC. The web server never serves it.

| File | What it holds |
|---|---|
| `AGENT_INSTRUCTIONS.md` | how to work on a site's copy: before, during, checking, handing over |
| `OVERVIEW.md` | what WCC does, its modules, roles, words, and where the code is |
| `CONVENTIONS.md` | the skeleton of a page, an endpoint and a migration, and how to change WCC so that a later merge stays easy |
| `DATA_MODEL.md` | what the main tables mean, and every table with its links (that list is generated) |
| `KEY_FLOWS.md` | the main workflows and the files that hold their rules |
| `REST_API.md` | how a program outside WCC talks to it |
| `RULES_INDEX.md` | generated: every file in `inc/` and the rule it holds |
| `context.json` | generated: version, counts, permissions, roles and REST resources, for a program |
| `generate-context.php` | writes the three generated parts from the code. `--check` only says whether they are current |
| `print-init-summary.php` | prints a short start text for a new session |

Do not edit a generated part by hand. After a change to `schema.sql`, `inc/`, the permissions, the languages or the REST
router, run `php _ai_ctxt/generate-context.php`.

A deeper guide to the code is in `docs/dev/`.
