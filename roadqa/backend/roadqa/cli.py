"""python -m roadqa.cli LABEL.json [--sample SAMPLE.json] [--batch N] [--out report.json]"""
from __future__ import annotations
import argparse, json, sys
from .engine import run_checks
from .sample import parse_sample
from .segments_label import normalize_label


def main(argv=None) -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("label"); ap.add_argument("--sample"); ap.add_argument("--batch", type=int)
    ap.add_argument("--out"); ap.add_argument("--schema")
    a = ap.parse_args(argv)
    label = json.load(open(a.label, encoding="utf-8-sig"))
    ctx = parse_sample(json.load(open(a.sample, encoding="utf-8-sig"))) if a.sample else None
    schema = json.load(open(a.schema, encoding="utf-8-sig")) if a.schema else None
    n = normalize_label(label, dataset_schema=schema)
    rep = run_checks(n.annotations, a.batch, ctx, n.tracks, n.n_frames, n.unmapped,
                     "loaded" if schema is not None else "not_loaded",
                     n.category_geometry_types, n.category_names)
    rep["input"] = {"frames": n.n_frames, "tracks": len(n.tracks), "links": n.link_count}
    if a.out:
        json.dump(rep, open(a.out, "w"), indent=1)
    print(f"verdict: {rep['verdict']}  tracks={len(n.tracks)} frames={n.n_frames} links={n.link_count}")
    print("by status:", rep["counts_by_status"])
    for rid, c in sorted(rep["counts_by_rule"].items()):
        ex = next(f for f in rep["findings"] if f["rule_id"] == rid)
        print(f"  {rid:8} x{c:<4} {ex['severity']:8} {ex['message'][:90]}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
