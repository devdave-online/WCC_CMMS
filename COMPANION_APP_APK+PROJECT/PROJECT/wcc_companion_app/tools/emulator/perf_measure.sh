#!/usr/bin/env bash
# CA-28: frame-time baseline for the companion app on emulator-5554 (or ANDROID_SERIAL).
# usage: perf_measure.sh <label> [scenarios...]   scenarios: idle menu rail panels   (default: all)
# For each scenario: reset gfxinfo, run a scripted interaction, then save
#   - the gfxinfo summary (frame-time percentiles, janky frames, missed vsync, slow UI thread)
#   - framestats (the last ~120 frames, each frame's duration) -> share under 16.7 ms / 8.3 ms
# into $OUT/<label>_<scenario>.txt and print one summary line per scenario.
# The app must be signed in and on the main menu (CMMS) when this starts. Every adb call is time-boxed.
set -u
label="${1:?label}"; shift
scen=("$@"); [ ${#scen[@]} -eq 0 ] && scen=(idle menu rail panels)
export MSYS_NO_PATHCONV=1
: "${ANDROID_SERIAL:=emulator-5554}"; export ANDROID_SERIAL
A="$LOCALAPPDATA/Android/Sdk/platform-tools/adb.exe"
PKG=com.wcc.companion
OUT="${OUT:-${TMPDIR:-/tmp}/wcc_shots/perf}"; mkdir -p "$OUT"
P="${PYTHON:-python}"
a() { timeout 60 "$A" "$@"; }
sw() { a shell input swipe "$@"; }

run_idle()   { sleep 10; }                                   # animated background, nothing touched
# categories: Tickets(0) Work Orders(1) Equipment(2) Toolings(3) Inventory(4); start focused on Equipment.
# Never swipe past either end here: that opens My Shift / Search.
# y 2280 is below the cards: on My Shift a sideways swipe over a row also opens it (3 Nov)
left()  { sw 800 2280 250 2280 250; sleep 0.8; }   # finger right->left: next category
right() { sw 250 2280 800 2280 250; sleep 0.8; }   # finger left->right: previous category
run_menu()   { left; left; right; right; right; right; left; left; }
run_rail()   { sw 540 1500 540 900 300; sleep 2;              # into the focused category (Equipment)
               for i in 1 2 3 4 5 6; do sw 850 1500 230 1500 220; sleep 0.6; done
               for i in 1 2 3; do sw 230 1500 850 1500 220; sleep 0.6; done
               sw 540 900 540 1500 300; sleep 1.5; }          # back out to the menu
run_panels() { right; right; right; sleep 1.5                  # past Tickets -> My Shift slides in
               left; sleep 1.5                                  # swipe left closes it
               left; left; sleep 1; }                          # back to Equipment

for s in "${scen[@]}"; do
  a shell dumpsys gfxinfo "$PKG" reset >/dev/null
  "run_$s"
  f="$OUT/${label}_${s}.txt"
  a shell dumpsys gfxinfo "$PKG" framestats > "$f"
  "$P" -I - "$f" "$label" "$s" <<'EOF'
import re, sys
path, label, scen = sys.argv[1:4]
t = open(path, encoding="utf-8", errors="replace").read()
def g(rx):
    m = re.search(rx, t); return m.group(1) if m else "?"
total, janky = g(r"Total frames rendered: (\d+)"), g(r"Janky frames: (\d+ \([\d.]+%\))")
p = [g(r"%sth percentile: (\d+)ms" % q) for q in (50, 90, 95, 99)]
slow_ui, missed = g(r"Number Slow UI thread: (\d+)"), g(r"Number Missed Vsync: (\d+)")
# framestats: rows after the header line that starts with Flags; duration = FrameCompleted - IntendedVsync
durs = []
for block in re.findall(r"---PROFILEDATA---\s*\n(.*?)---PROFILEDATA---", t, re.S):
    lines = [l for l in block.strip().splitlines() if l.strip()]
    if not lines or not lines[0].startswith("Flags"): continue
    hdr = lines[0].rstrip(",").split(",")
    iv, fc = hdr.index("IntendedVsync"), hdr.index("FrameCompleted")
    for l in lines[1:]:
        c = l.rstrip(",").split(",")
        if len(c) <= fc or c[0] != "0": continue
        d = (int(c[fc]) - int(c[iv])) / 1e6
        if 0 < d < 5000: durs.append(d)
n = len(durs)
o16 = sum(d > 16.7 for d in durs); o8 = sum(d > 8.33 for d in durs)
srt = sorted(durs)
med = srt[n // 2] if n else 0
print(f"{label:>10} {scen:<7} frames={total:>5} janky={janky:<13} p50/90/95/99={'/'.join(p)}ms slowUI={slow_ui} missedVsync={missed} | last{n}: median={med:.1f}ms >16.7ms={o16} ({(100*o16/n if n else 0):.0f}%) >8.3ms={o8} ({(100*o8/n if n else 0):.0f}%)")
EOF
done
