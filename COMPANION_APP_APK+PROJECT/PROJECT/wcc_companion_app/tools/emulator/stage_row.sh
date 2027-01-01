#!/usr/bin/env bash
# Stage / remove ONE queue row in the companion app's database on emulator-5554.
# usage: stage_row.sh refused|pending|delete
# A PENDING row is sent on the next sync - only stage it while adb reverse is removed and Wi-Fi is off.
set -u
mode="$1"
export ANDROID_SERIAL=emulator-5554 MSYS_NO_PATHCONV=1
A="$LOCALAPPDATA/Android/Sdk/platform-tools/adb.exe"
D=${TMPDIR:-/tmp}/wcc_shots/db
P="${PYTHON:-python}"
if [ "$mode" = "pending" ]; then
  if "$A" reverse --list | grep -q 9443 || [ "$("$A" shell settings get global wifi_on | tr -d '\r')" != "0" ]; then
    echo "REFUSING: pending row while the emulator can reach the server"; exit 3
  fi
fi
"$A" shell am force-stop com.wcc.companion
rm -f "$D"/*
for f in wcc_companion.db wcc_companion.db-wal wcc_companion.db-shm; do "$A" exec-out run-as com.wcc.companion cat "databases/$f" > "$D/$f" 2>/dev/null; done
"$P" -I - "$D/wcc_companion.db" "$mode" <<'EOF'
import sqlite3, sys, time
db, mode = sys.argv[1], sys.argv[2]
c = sqlite3.connect(db)
c.execute("delete from pending_ticket_op where opId = 'ca27-badge-test'")
if mode in ("refused", "pending"):
    now = int(time.time() * 1000)
    c.execute("""insert into pending_ticket_op
        (opId, ticketId, type, payloadJson, createdAt, retryCount, lastError, status, expectedBaseStatus, owner, madeAtServer, acknowledgedAt)
        values ('ca27-badge-test', 'OT-CA27-BADGE-TEST', 'COMMENT',
                '{"ticket_id":"OT-CA27-BADGE-TEST","comment_text":"badge test"}', ?, 0,
                ?, ?, NULL, 'technician001', ?, NULL)""",
        (now, "CA-27 badge test row" if mode == "refused" else None, mode.upper(), now))
c.commit()
c.execute("pragma wal_checkpoint(TRUNCATE)"); c.execute("pragma journal_mode=DELETE"); c.close()
c = sqlite3.connect(db)
print("rows:", c.execute("select opId, status, owner from pending_ticket_op").fetchall(), "| integrity:", c.execute("pragma integrity_check").fetchone()[0])
EOF
"$A" push "$D/wcc_companion.db" /data/local/tmp/wcc_companion.db >/dev/null && \
"$A" shell "run-as com.wcc.companion sh -c 'cp /data/local/tmp/wcc_companion.db databases/wcc_companion.db; rm -f databases/wcc_companion.db-wal databases/wcc_companion.db-shm'" && \
"$A" shell rm /data/local/tmp/wcc_companion.db && echo "pushed ($mode)"
