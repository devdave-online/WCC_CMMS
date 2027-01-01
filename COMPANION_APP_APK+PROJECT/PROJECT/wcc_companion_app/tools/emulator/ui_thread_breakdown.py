"""CA-28: per-scenario UI-thread / render-thread cost from perf_measure.sh's framestats files.

usage: python ui_thread_breakdown.py <dir> <label> [<label> ...]
On the emulator the GPU stage adds ~14 ms to every frame of ANY app (the Settings app scrolls at a
30 ms median there), so total frame time says nothing about a phone. UI-thread work does: it is
the app's own CPU per frame and must stay well under 8.3 ms for 120 Hz.
  UI work      = SyncQueued - HandleInputStart (or AnimationStart when there was no input)
  render thread = SwapBuffers - SyncStart
"""
import glob
import os
import re
import sys

root = sys.argv[1]
for label in sys.argv[2:]:
    for path in sorted(glob.glob(os.path.join(root, f"{label}_*.txt"))):
        t = open(path, encoding="utf-8", errors="replace").read()
        rows = []
        for block in re.findall(r"---PROFILEDATA---\s*\n(.*?)---PROFILEDATA---", t, re.S):
            lines = [l for l in block.strip().splitlines() if l.strip()]
            if not lines or not lines[0].startswith("Flags"):
                continue
            h = lines[0].rstrip(",").split(",")
            ix = {k: i for i, k in enumerate(h)}
            for l in lines[1:]:
                c = l.rstrip(",").split(",")
                if c[0] != "0":
                    continue
                v = lambda k: int(c[ix[k]])
                start = v("HandleInputStart") if v("HandleInputStart") > 0 else v("AnimationStart")
                rows.append(((v("SyncQueued") - start) / 1e6, (v("SwapBuffers") - v("SyncStart")) / 1e6))
        if not rows:
            continue
        q = lambda i, p: sorted(r[i] for r in rows)[min(len(rows) - 1, int(len(rows) * p))]
        scen = os.path.basename(path)[len(label) + 1:-4]
        over = sum(r[0] > 8.33 for r in rows)
        print(f"{label:>10} {scen:<7} UI work median {q(0, .5):5.1f}  p90 {q(0, .9):5.1f}  p99 {q(0, .99):5.1f} ms | "
              f"render thread median {q(1, .5):4.1f} ms | UI work > 8.3 ms: {over}/{len(rows)}")
