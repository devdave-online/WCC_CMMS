# Current state (after OB1.0.0)

**Last sync:** 2026-10-21 (CA-13)  
**Version fields:** `1.5.0` / `10500` / `OB1.5.0` since 2026-10-21. The project owner chose to match the web app's OB1.5.0 line.  
**Work tracking:** the companion board (CA-xx items). `PROJECT_STATUS_OB1.0.0.md` is the record of what shipped in OB1.0.0. Where the two disagree, this file is the one that is current.

---

## 1. What changed since OB1.0.0

| Area | OB1.0.0 | Now |
|------|---------|-----|
| SDK | min 23 / compile 34 | min **24** / target 34 / compile **37** |
| Transport | cleartext HTTP allowed | **HTTPS only** (`network_security_config.xml`: `cleartextTrafficPermitted="false"`; system, user and `@raw/plant_ca` anchors). `ServerAddress.normalize()` turns any typed address into `https://…/api/v1/`; `upgradeSaved()` rewrites an old `http://` address the first time it is read (CA-06) |
| Release build | R8 off | R8 **on**, resources shrunk. Keep rule for `data/remote/models/**` (Gson maps by property name; the outbox `payloadJson` uses the same classes) |
| Cookies | plain CookieJar | `MergingCookieJar`: one cookie per name+domain+path, latest wins, expired ones dropped. Sign-in sets PHPSESSID twice in one reply; the old jar sent the stale one first and every legacy call answered 401 (CA-25) |
| Sign-in | through the shared client | `@Named("signIn")` Retrofit with redirects **off**. `login.php` answers 200 for a fresh sign-in and 302 to the hub when the session is already signed in; following the 302 fetched the whole hub page |
| Boot requests | ~60, two sign-ins | ~21, one sign-in. `SyncCoordinator.syncNow(skipIfFreshMs = AUTO_SYNC_FRESH_MS)` (60 s) dedups; the view models no longer pull on `init` |
| v1 lists | one page (50 or 100 rows) | `fetchAllV1Pages` follows pages while they come back full (`V1_PAGE_CAP = 100`, `meta.returned`). Equipment, parts, tickets and work orders (CA-01, CA-03) |
| Factory pulse | none | `/api/ppr/health.php` + `/api/ppcl/health.php`. Per-line counts only come back for `ppr.view` / `ppcl.view` (or loopback); without them the chip says "Production online" (CA-05) |

## 2. Offline queue (CA-04, CA-09)

Room tables `pending_ticket_op` and `pending_media` (DB version 5; `MigrationTest` proves a 4 → 5 upgrade keeps queued work).

| Status | Meaning |
|--------|---------|
| `PENDING` | waiting for the plant |
| `IN_FLIGHT` | being sent |
| `FAILED` | the server or network failed; retried, `retryCount` counts the tries |
| `REFUSED` | the server said no for good (for example a role that cannot close out). Kept for its owner, never retried |

- `OutboxRules` decides between RETRY and REFUSED. A 403 is REFUSED only when the message is about a missing permission (`notPermittedMessage`); any other 403, and 423, are RETRY.
- Refusals the owner acknowledged ("Got it") stay on the phone. `countKept()` counts them, and a tap on the Live badge opens the outbox sheet while any are kept.
- Signing out with unsent work warns with the count; the button reads "Sign out anyway".
- Rows belong to the user who queued them (`owner`). Another user signing in on the same phone does not send them.

## 3. Build types

| Type | What it is for |
|------|----------------|
| `debug` | development. **Never judge smoothness on it**: it runs about 2× slower than release |
| `release` | R8 + shrink, release signing |
| `benchmark` | `initWith(release)`, debug-signed, not debuggable, `<profileable shell="true">`. **Use it for every performance judgement** |
| `profiling` | benchmark without R8, for capturing the baseline profile |

**Baseline profile:** `app/src/main/baseline-prof.txt`, captured with `tools/emulator/capture_baseline_profile.sh` on the `profiling` build. AGP rewrites it through R8 for release. Capture it again after large UI changes.

## 4. Performance rules (CA-28)

- Read animated State only inside `offset {}`, `graphicsLayer {}`, `drawBehind {}` or layout lambdas, never in composition. Reading it in composition recomposes the whole subtree every frame.
- Thresholds on animated values go through `derivedStateOf`.
- `key(index)` goes outside the item's Box in hand-built carousels.
- For tint-like alpha on icons, use `CompositingStrategy.ModulateAlpha`.
- `ModuleBackground(animate = …)` stops while an overlay covers it.
- `HighRefreshRate` (`ui/perf`): pins the fastest display mode on touch and releases it 2.5 s later. `LocalHighRefreshRate.holdFor(ms)` keeps it pinned for an animation that is not touch-driven. `HighRefreshWhile(active)` keeps it pinned while a composable is active.

**Measured on the emulator** (UI-thread time per frame, median / p90):

| Interaction | Before | After |
|-------------|--------|-------|
| Menu swipe | 12.3 / 21.5 ms (debug) | 2.6 / 6.3 ms (benchmark + R8 + fixes) |
| Idle | 6.9 ms | 1.2 ms |

3 Nov 2026, benchmark build with the glass forms and all translations, host calibrated (Settings 0.7-0.8 ms): idle 0.8-1.2 / 1.5-2.0, menu swipe 1.2-1.5 / 2.8-3.1, rail 0.9-1.3 / 2.7-3.5, My Shift 0.9 / 1.9 ms. At most 1 frame in 120 went over the 8.3 ms budget in any scenario. Wait for the load average to fall below 2 after a cold boot before measuring (a boot gave 30 and a System UI "not responding" dialog).

The emulator adds about 14 ms of GPU time to every app's frames, so only UI-thread numbers compare. Calibrate against the Settings app first, because a loaded host triples every number. The final 120 Hz check needs a real device.

Tools in `tools/emulator/`:
- `perf_measure.sh`
- `ui_thread_breakdown.py`
- `atrace_main_thread.py`
- `stage_row.sh`: stages queue rows for UI checks. Rows are REFUSED only, or PENDING only while offline; delete them before reconnecting.

## 5. Tests

- 112 JVM unit tests: `:app:testDebugUnitTest`.
- 2 instrumented tests: `:app:connectedDebugAndroidTest` (the app id check and the Room migration).
- Every new test is baited: break the code it guards and see it fail.

## 6. Housekeeping done (CA-13)

- `ExampleInstrumentedTest` asserted the Kotlin namespace and had failed on every connected run. It now asserts `com.wcc.companion`.
- The unused KSP plugin declaration was removed from the root build and `libs.versions.toml`. Hilt and Room run on kapt.
- `WccWaveBackground.kt.bak` was moved to `_attic/` (see `_attic/README.md`), not deleted.

---

**Sole author: Project owner**
