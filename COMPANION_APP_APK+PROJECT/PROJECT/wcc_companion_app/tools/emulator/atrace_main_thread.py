"""CA-28: summarise an atrace text dump for one app's main thread.

usage: python atrace_main_thread.py <atrace.txt> [package] [first_ms]
Prints the app's main-thread slices (B/E pairs from tracing_mark_write) that start within the
first `first_ms` ms after the app process's first event: the longest top-level slices, then the
total time per slice name (all depths), so start-up cost can be attributed.
"""
import re
import sys
from collections import defaultdict

path = sys.argv[1]
pkg = sys.argv[2] if len(sys.argv) > 2 else "com.wcc.companion"
first_ms = float(sys.argv[3]) if len(sys.argv) > 3 else 4000.0

line_rx = re.compile(r"^\s*(?P<task>.+?)-(?P<tid>\d+)\s+\(\s*(?P<tgid>[\d-]+)\)\s+\[\d+\]\s+\S+\s+(?P<ts>[\d.]+):\s+tracing_mark_write:\s+(?P<ev>[BEC])\|(?P<pid>\d+)(?:\|(?P<name>.*))?$")
events = []
pids_named = set()
for line in open(path, encoding="utf-8", errors="replace"):
    m = line_rx.match(line)
    if not m:
        continue
    events.append((float(m["ts"]) * 1000.0, int(m["tid"]), int(m["pid"]), m["ev"], (m["name"] or "").strip(), m["task"].strip()))

# the app's pid: the pid whose main thread (tid == pid) emits bindApplication
app_pid = None
for ts, tid, pid, ev, name, task in events:
    if ev == "B" and name.startswith("bindApplication") and tid == pid:
        app_pid = pid
        break
if app_pid is None:
    for ts, tid, pid, ev, name, task in events:
        if pkg[-15:] in task and tid == pid:
            app_pid = pid
            break
if app_pid is None:
    sys.exit("app main thread not found")

main = [(ts, ev, name) for ts, tid, pid, ev, name, task in events if tid == app_pid and ev in "BE"]
t0 = main[0][0]
stack, slices = [], []
for ts, ev, name in main:
    if ev == "B":
        stack.append((ts, name, len(stack)))
    elif stack:
        b_ts, b_name, depth = stack.pop()
        slices.append((b_ts - t0, ts - b_ts, depth, b_name))
slices = [s for s in slices if s[0] <= first_ms]
span = max((s[0] + s[1]) for s in slices) if slices else 0
print(f"app pid {app_pid}; main-thread slices in the first {first_ms:.0f} ms: {len(slices)}; last ends at {span:.0f} ms")

print("\nLongest top-level slices:")
for start, dur, depth, name in sorted((s for s in slices if s[2] == 0), key=lambda s: -s[1])[:18]:
    print(f"  @{start:8.1f} ms  {dur:8.1f} ms  {name[:110]}")

agg = defaultdict(lambda: [0.0, 0])
for start, dur, depth, name in slices:
    key = re.sub(r"\d+", "#", name)[:90]
    agg[key][0] += dur
    agg[key][1] += 1
print("\nTotal time per slice name (all depths, nested time counted in each level):")
for key, (tot, n) in sorted(agg.items(), key=lambda kv: -kv[1][0])[:40]:
    print(f"  {tot:9.1f} ms  x{n:<5} {key}")

frames = [s for s in slices if s[3].startswith("Choreographer#doFrame")]
if frames:
    long = [f for f in frames if f[1] > 16.7]
    print(f"\nChoreographer frames: {len(frames)}; over 16.7 ms: {len(long)}; over 8.3 ms: {sum(f[1] > 8.33 for f in frames)}")
    for start, dur, depth, name in sorted(long, key=lambda s: -s[1])[:8]:
        print(f"  @{start:8.1f} ms  {dur:8.1f} ms  {name}")
