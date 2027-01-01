#!/usr/bin/env bash
# CA-28: capture the app's baseline profile on emulator-5554 (API 33+) without a macrobenchmark module.
#   1. install the PROFILING build (release code, NOT shrunk -> real class/method names; debug-signed, data kept)
#   2. reset ART's profile, then walk the journeys users actually take (cold start, menu, every rail,
#      My Shift, Search, Profile, the module switcher, the scanner)
#   3. `pm dump-profiles --dump-classes-and-methods` -> human-readable profile -> app/src/main/baseline-prof.txt
# The release / benchmark build ships it (AGP rewrites it through R8); profileinstaller installs it.
# Needs: signed in on the emulator, main menu on CMMS / Equipment, phone size, portrait.
# Every adb call is time-boxed. Nothing is sent to the server except the app's own reads.
set -u
export MSYS_NO_PATHCONV=1
: "${ANDROID_SERIAL:=emulator-5554}"; export ANDROID_SERIAL
A="$LOCALAPPDATA/Android/Sdk/platform-tools/adb.exe"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PKG=com.wcc.companion
ACT=com.wcc.companion/com.example.wcc_companion_app.MainActivity
a() { timeout 60 "$A" "$@"; }
sw() { a shell input swipe "$@"; sleep 0.9; }
left()  { sw 800 1300 250 1300 250; }      # next category / next card
right() { sw 250 1300 800 1300 250; }      # previous
up()    { sw 540 1500 540 900 300; sleep 1.2; }   # into the focused category
down()  { sw 540 900 540 1500 300; sleep 1.2; }   # back out
cold()  { a shell am force-stop $PKG; sleep 2; a shell am start -W -n $ACT | grep -o 'TotalTime: [0-9]*'; sleep 15; }

echo "== install profiling build"
a install -r "$(cygpath -m "$ROOT")/app/build/outputs/apk/profiling/app-profiling.apk" | tail -1
a shell cmd package compile --reset $PKG >/dev/null
echo "== cold starts"; cold; cold; cold
echo "== menu"; left; left; right; right; right; right; left; left            # back on Equipment
echo "== rails"
right; right; up; left; left; right; down                                   # Tickets
left; up; left; left; right; down                                           # Work orders
left; up; left; left; left; right; down                                     # Equipment (322 cards)
left; up; left; right; down                                                 # Toolings
left; up; left; left; right; down                                           # Inventory
left; up; left; right; down                                                 # History
echo "== search + my shift"
left; sleep 1.5; right; sleep 1                                             # past History -> Search, close
right; right; right; right; right; right; sleep 1.5; left; sleep 1          # past Tickets -> My Shift, close
left; left; sleep 1                                                          # back to Equipment
echo "== profile"
a shell input tap 752 214; sleep 3; sw 540 1500 540 1150 400; sw 540 1500 540 1150 400; sw 540 1150 540 1500 400
a shell input keyevent 4; sleep 2
echo "== module switcher (hold, spin, close - no switch)"
a shell "input motionevent DOWN 540 1270; sleep 3.4; input motionevent UP 540 1270"; sleep 1.5
sw 700 1500 700 1200 250; sw 700 1200 700 1500 250; sw 700 1500 700 1100 150; sleep 1.5
a shell input keyevent 4; sleep 2
echo "== scanner (Equipment card -> Scan -> close)"
up; a shell input tap 639 2203; sleep 4; a shell input keyevent 4; sleep 2; down
echo "== dump"
a shell pm dump-profiles --dump-classes-and-methods $PKG | tail -1
a shell cat /data/misc/profman/$PKG-primary.prof.txt > "$ROOT/app/build/captured-baseline-prof.txt"
wc -l "$ROOT/app/build/captured-baseline-prof.txt"
