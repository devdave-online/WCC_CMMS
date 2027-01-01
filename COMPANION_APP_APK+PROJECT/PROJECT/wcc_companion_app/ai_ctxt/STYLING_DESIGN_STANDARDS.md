# WCC Companion — Styling Design Standards

**Sole author:** Project owner  
**Status:** LOCKED baseline (user-approved design, CA-27 "visual upgrade")  
**Captured:** 2026-10-22 · replaces the 2026-07-26 baseline  
**Rollback target:** this document + the code paths under *Source of truth* when UI drifts.

Agents **must** read this before changing any screen, card, panel, dialog, top bar, text or animation. The look is the project owner's own ("our style is unique and solid … polish it, don't copy anyone"): no app, web page or design system is copied. Do not "improve" sizes, colours or motion without re-checking against these rules.

---

## 1. Source of truth (code)

| Area | Path |
|------|------|
| Glass surfaces, canvas, palette helpers | `app/.../ui/theme/Glass.kt` → `WccGlass`, `WccCanvas`, `glassSurface`, `glassControl`, `toneText`, `LocalWccScale` |
| Status colours (every module) | `ui/theme/WccStatus.kt` → `WccStatus` (+ `Color.kt` `TicketStatus*`) |
| Typography + text style choice | `ui/theme/Type.kt` → `WccType` / `LocalWccType`; `ui/theme/AppearancePrefs.kt` → `TypeStyle` |
| Motion tokens | `ui/theme/Motion.kt` → `WccMotion` |
| Theme / system bars | `ui/theme/Theme.kt` |
| Small parts | `ui/components/WccGlassKit.kt` → `WccPill`, `WccEyebrow`, `WccTileLabel`, `WccFactGrid`, `WccHeroIcon`, `WccIconTile`, `pressScale` |
| Rail cards | `ui/components/WccHeroCard.kt` → `HeroModel`, `HeroCard`, `HeroCardLandscape`; `ui/components/RailItemScaffold.kt` |
| Card actions | `ui/components/OrbiterMenu.kt` |
| Main menu | `ui/components/MmmLayout.kt` (discs, title + live line, assemble), `ui/rails/RailLive.kt` |
| Top bar | `ui/components/WccTopBar.kt` |
| Panels | `ui/panels/PanelScaffold.kt` → `PanelScaffold`, `PanelCard`, `PanelRow`, `PanelEmpty`; `StatTile` in `MyShiftPanel.kt` |
| Sheets and dialogs | `ui/components/WccComponents.kt` → `WccDetailModal`, `WccDetailHeader`, `WccDetailInfoRow`; `WccConfirmDialog.kt` |
| Tall forms (CA-49) | `ui/components/WccFormKit.kt` → `WccFormSheet`, `WccFormSection`, `WccFormDropdown`, `WccFormChoice`, `WccFormAction`, `WccFormError`, `WccQtyStepper`; short forms `ui/ppr/WorkBlockScreen.kt` → `WbSheet`, `WbButtons`, `wbFieldColors` |
| Brand intro / sign-in | `ui/components/BrandIntro.kt`, `ui/auth/LoginScreen.kt`, `res/values(-v31)/themes.xml` |
| Navigation guide | `ui/components/GestureCoachDialog.kt` → `NavGuide` |
| Texts (all languages) | `tools/locale/modules/en.json` (+ `<loc>.json`) → `tools/gen_locale_strings.py` → `res/values*/strings.xml`; read with `ModuleText.s(R.string.key, args)` |

---

## 2. Design language (the project owner's picks)

| Topic | Rule |
|-------|------|
| Surfaces | **Glass edge**: translucent fill, a 1 dp top-to-bottom gradient edge, a soft shadow, a faint radial glow in the card's status hue from the top-left. Always `glassSurface` / `glassControl`, never a stock `Card`/`Surface` look. |
| Icons | **Rounded** (`Icons.Rounded.*`) everywhere. |
| Light mode | **Brighter**: canvas `#F6F8FC → #E7EDF5`; system bars take the canvas's top / drawn bottom colour (`WccCanvas.top`, `barBottom`) — no bands. Dark canvas `#0A0F1D → #1E293B`. |
| Typography | User choice in Profile: **Inter** (default, `res/font/inter_*`), Roboto refined, Roboto Black (the original). Always a `LocalWccType` style; no raw `fontSize`/`FontWeight` in new UI. |
| Status colours | One palette for all modules = the CMMS hues (`WccStatus`): red EF4444, orange EA580C, amber F59E0B, green 22C55E, sky 0EA5E9, blue 3B82F6, grey 6B7280, violet 8B5CF6. Text in light mode via `toneText`. A module card's hue comes from `WccStatus.forWord(entry.status ?: badge)`; no status = the module accent. |
| Glove-friendly | Touch targets ≥ 48 dp; action pills 56 dp tall; segmented controls 52 dp. |
| Human-centric | Every action is labelled ("labeled but keep visual style … human centric design across the whole compapp"). Nothing looks disabled unless it is. |

---

## 3. Screens and components

### Top bar — "Calm"
Module chip (accent ring, hold 1.5 s = fast switch) · one **status pill** (Live / Syncing / Conflict · n / Offline · n unsynced, plus `FH n%`; FH hides first when space is short; tap = today's Live behaviour) · help (?) · theme · initials. Language lives in Profile. `TopBarChipRow` keeps the buttons' room; the pill ellipsizes only if alone too wide.

### Main menu — "Title + live line"
Glass discs (accent glow + ring that strengthens with focus); title under the focused disc + one live line from data the rails already hold (`RailLive`). Titles never break inside a word: one word stays on one line, several words wrap to two, both shrink to fit (14 sp min). Breathe 1.025 over 2.6 s, in the layer.

### Rail cards — "Hero, refined"
`HeroModel` → status pills on top (status left, priority/category right), hero icon 64 dp, mono ID, title (the machine / the job), body (3 lines), then **facts grid** (label/value, 2 columns phone, 3 tablet) or module **stats tiles** / **lines**, caption, footer. Module cards use the same layout as CMMS cards.  
Stat tile labels use `WccTileLabel` (wrap at spaces, shrink to 8 sp, never "DATENS…"); tiles in a row share one height (`IntrinsicSize.Min`), figures top-aligned.

### Card actions — "Labelled"
Under the card, no container bubble: the **first action is a labelled pill in the module colour** (icon + text inside, 56 dp), any further action is a **labelled glass pill** with its icon tinted by meaning. Space stays reserved when the card is not focused (fade + 8 dp drop in the layer), so cards never jump.

### Layout
- Tablet: text and targets ×1.12 (`LocalWccScale`), **wide card**: portrait item spacing `(w × 0.7375).coerceIn(320, 590)`, card width = slot − 50 (phone slot − 16), panels max 640 dp centred.
- Landscape: **card under the bars** (`HeroCardLandscape`), rail inset 112 dp, spacing 172 (phone) / 224 (tablet).

### Panels (My Shift, Search, module panels)
`PanelScaffold` (title, subtitle, glass swipe hint), `PanelCard` (eyebrow title; "(n)" becomes a count pill), `PanelRow` (title, mono id, subtitle, status dot, trailing), `StatTile`. Search = glass pill field + filled scan circle in the module colour — the same in every module.

### Sheets and dialogs
`WccDetailModal` grows from the tapped card (`DetailOrigin`), scrim, grabber, "Back or tap outside to close" hint; content-sized, tablet max 640 dp. Yes/no questions use `WccConfirmDialog` (glass card, two labelled pills; red for destructive). The Navigation guide, beta disclaimer and pairing screen use the same glass card.  
Tall forms (take-over, hold, close-out, ticket details, work order, scan result) are a `WccFormSheet`: header, their own scroll, sticky actions under it. Text fields are outlined with no fill (`wbFieldColors`): a filled field shows a darker notch behind its floating label. Chips wrap to the next line, they are never cut at an edge. Short forms (Hold, Close-out, Work order, Scan result) are only as tall as their content; in landscape the header scrolls and only the actions stay fixed. Pill buttons use `WccButtonLabel`, short titles `WccShortTitle`: one line that steps down to fit.

### Profile
Glass hero (initials avatar, name, **server account name**, badge, role pill) · glass cards with eyebrow titles · Appearance card (Text style tiles, Language, How to navigate) · settings rows (`SettingRow`: tinted icon tile, title, subtitle, control) · Sign Out as a red-tinted pill.

### Navigation help — CA-07
No Back-gesture edge reservation. The "How to navigate" guide (orientation-aware steps) opens **once by itself** after the first sign-in, and from ? and Profile at any time.

---

## 4. Motion — "Polished" (`WccMotion`)

| Moment | Rule |
|--------|------|
| Cold start / sign-in | **Brand intro**: navy splash (values-v31) → live orb → the menu assembles from the focused disc outwards (760 ms), or the sign-in card rises. Sign-in names its steps, says "Welcome, <name>" in green, shakes on a wrong password. |
| Module change | **Glide**: step-back (180 ms) → new module's discs assemble (620 ms), chip code rolls, background crossfades. No animated colour scheme. |
| Cards | enter 300 ms (rise 24 dp), exit 200 ms; press scale 0.96. |
| Panels | in 340 / out 240 ms, emphasized easing. |
| Sheets | grow 340 ms, content after 120 ms. |

---

## 5. Texts and languages (CA-17)

1. **No hard-coded user-facing text.** Add the English to `tools/locale/modules/en.json` (`mod_*` module texts, `ui_*` app texts), run `python tools/gen_locale_strings.py`, read with `ModuleText.s(R.string.key, args)` (or `stringResource`). Never hand-edit `strings.xml`.
2. Placeholders are positional (`%1$s`, `%1$d`); version codes go in as `%s` (ASCII digits).
3. Status and priority codes (tickets, work orders, toolings) are keys, not text (CA-50, David, 3 Nov 2026): what is shown comes from `StatusWords`, colours and logic read the language-free code, and a code the app does not know is shown as it came. Other server values (tiers, roles, names) and the server's own sentences are shown as data, never translated. Choices the server must receive in English (fault types, hold reasons, PPCL shifts) keep the English as the value sent; only the word shown is a key.
   Sentences saved with queued work stay English in the phone's database and are translated where they are shown (`QueueText.show`, CA-51), so an item queued before an update or a language change reads right too: a new one needs its row in `QueueText.SENTENCES` (`QueueTextTest` compares it with the sender and with `en.json`). Anything said once and not saved reads `ModuleText.s` at the source.
4. Layout must survive long languages (German, Tamil) and right-to-left (Arabic): shrink or wrap, never cut a word.
   Right-to-left (CA-49): every `WccType` style takes its direction from its own text (`TextDirection.Content`), `mono` is always left-to-right, and `ModuleText` isolates data arguments in RTL languages. Don't use `type.mono` on a box wider than its text (`weight`, `fillMaxWidth`): it would sit on the wrong side. A date or code shown alone goes through `ModuleText.data()`, and so does every piece of data in a line joined with " · " that can start with a translated word: in Arabic "3-Axis Machining" turned into "Axis Machining-3" the moment the status before it was translated (CA-50).
   Pills and card buttons step down before a word is cut (`WccPill`, `WccButtonLabel`, CA-50). Two card buttons share the row by `buttonSplit`: whole when they fit, else both words shrink together. A status keeps its width beside a neutral pill (`statusFirstSplit`), because the card's facts repeat that one. Capitals go through `capitals()` in composables, so Turkish keeps its dotted İ. A panel row's subtitle is one line; when the end of it must stay readable, as with a certificate's state and date, give it `subtitleLines = 2`.
5. Unit tests that hit texts call `EnglishModuleText.install()`.

---

## 6. Performance (CA-28 — do not regress; target 120 Hz)

1. Animated values are read only in `graphicsLayer {}`, `offset {}` or draw lambdas — never in composition.
2. Virtualize: compose only focus ±2 cards and ±2 discs; one shared infinite transition for the breathe, running only while visible.
3. Keep rail-card shadows small; no per-frame shadow or size changes.
4. Finger-less animations hold the high refresh rate with `HighRefreshWhile(active)`.
5. Custom `Layout`s give explicit intrinsics (an unbounded measure crashed the top bar once).

Reference numbers (phone, benchmark build, 2026-10-21): cold start ≈ 0.2 s to the first screen, ~120 fps, ≈ 0.2 % janky frames.

---

## 7. Anti-patterns (explicitly rejected)

| Do not | Why |
|--------|-----|
| Stock Material dialogs / cards / filled grey buttons | Off-style; the grey Hold disc in a bubble was rejected ("ugly hold button") |
| Module screens styled differently from CMMS | Rejected ("inconsistencies between cmms style and other modules styles") |
| Per-module status colours | One meaning = one colour |
| Unlabelled icon-only actions | Not human-centric |
| Hard-coded English | Breaks 33 languages |
| Cutting a word with an ellipsis or a mid-word break | Breaks long and joined scripts |
| Reading animated state in composition | Recomposes every frame (jank) |
| Copying another app's or the web's look | The style is the project owner's own |

---

## 8. Rollback checklist

1. Open this file and the paths in §1.
2. Surfaces glass (§2), status colours from `WccStatus`, icons Rounded, `LocalWccType` styles.
3. Cards: pills on top, Hero layout, labelled pill actions (§3).
4. Texts from `en.json` (§5); performance rules (§6).
5. Reference screenshots: the CA-27 emulator set (light/dark, landscape, tablet, German, Arabic).

---

## 9. Change policy

- **Allowed without re-lock:** bug fixes that keep these rules; new texts through §5; new fields on sheets; backend wiring.
- **Requires the project owner's visual OK:** any change to surfaces, palette, typography choices, card or action layout, motion timings, top bar or menu structure.
- When locking a new baseline, update the **Captured** date at the top.

---

*End of locked styling baseline.*

---

**Sole author: Project owner**
