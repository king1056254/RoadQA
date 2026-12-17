"""Normalise a Segments.ai point-cloud *sequence* label JSON into RoadQA objects.

Format learned from a real sample (format_version 0.1):
  attributes.frames[i].annotations[]: {id, track_id, category_id, type: polyline|polygon|cuboid,
      points[[x,y,z]] | position/dimensions/rotation, attributes{}, index, is_keyframe}
  attributes.links[]: {from_id, to_id, attributes{}}   (directional records, global to the sequence)
Category names are read from the Segments.ai dataset schema. If no schema is supplied, IDs remain unmapped.
Map features repeat in every frame, so one representative (most common) state per track is validated
statically and all frames are compared by the temporal validator.
"""
from __future__ import annotations
import json, math
from collections import Counter, defaultdict
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any
from .models import Annotation, Link
from .dataset_schema import schema_categories

CATEGORY_MAP_PATH = Path(__file__).parent / "rules" / "category_map.json"


def load_category_map(path: str | None = None) -> dict:
    with open(path or CATEGORY_MAP_PATH, encoding="utf-8") as f:
        return json.load(f)


@dataclass
class TrackInfo:
    track_id: int
    category: str
    dynamic: bool
    frames_present: int = 0
    present_frames: list[int] = field(default_factory=list)
    geom_deviating_frames: list[int] = field(default_factory=list)
    attr_deviating_frames: list[int] = field(default_factory=list)
    max_displacement: float | None = None


@dataclass
class NormalizedLabel:
    annotations: list[Annotation]
    tracks: dict[int, TrackInfo]
    n_frames: int
    unmapped: dict[str, dict[str, Any]]
    link_count: int
    labeled_frames: int
    category_geometry_types: dict[str, list[str]]
    category_names: dict[str, str]


def _geom(x: dict) -> tuple:
    if x["type"] == "cuboid":
        p, d, r = x.get("position") or {}, x.get("dimensions") or {}, x.get("rotation") or {}
        return tuple(round(v, 5) for v in (*(p.get(k, 0) for k in "xyz"), *(d.get(k, 0) for k in "xyz"),
                                             *(r.get(k, 0) for k in ("qx", "qy", "qz", "qw"))))
    return tuple(tuple(round(c, 5) for c in pt) for pt in x.get("points", []))


def _attrs_sig(x: dict) -> str:
    return json.dumps(x.get("attributes", {}), sort_keys=True, default=str)


def canon_attrs(cls: str, raw: dict, cmap: dict) -> dict:
    al = cmap["attribute_aliases"].get(cls, {})
    ign = set(cmap["ignored_attributes"]) | set(cmap.get("ignored_by_class", {}).get(cls, []))
    out: dict[str, Any] = {}
    for k, v in raw.items():
        if k in ign or v is None:
            continue
        name = al.get(k, k)
        if isinstance(v, list) and len(v) == 1 and name != "direction":
            v = v[0]
        out[name] = v
    return out


def _displacement(a: tuple, b: tuple, cuboid: bool) -> float | None:
    if cuboid:
        return math.dist(a[:2], b[:2])
    if len(a) != len(b):
        return None
    return max((math.dist(p[:2], q[:2]) for p, q in zip(a, b)), default=0.0)


def normalize_label(label: dict, cmap: dict | None = None, dataset_schema: dict | None = None) -> NormalizedLabel:
    cmap = cmap or load_category_map()
    schema_by_id = schema_categories(dataset_schema) if dataset_schema is not None else {}
    attrs = label.get("attributes", label)
    frames = attrs.get("frames", [])
    per_track: dict[int, list[tuple[int, dict]]] = defaultdict(list)
    id_to_track: dict[int, int] = {}
    category_geometry_types: dict[str, set[str]] = defaultdict(set)
    for fi, f in enumerate(frames):
        for x in f.get("annotations", []):
            per_track[x["track_id"]].append((fi, x))
            id_to_track[x["id"]] = x["track_id"]
            category_geometry_types[str(x["category_id"])].add(x["type"])

    anns: dict[int, Annotation] = {}
    tracks: dict[int, TrackInfo] = {}
    unmapped: dict[str, dict[str, Any]] = {}
    for tid, items in per_track.items():
        first = items[0][1]
        cid = str(first["category_id"])
        schema_category = schema_by_id.get(cid)
        cls = schema_category["name"] if schema_category else None
        dynamic = cls in cmap.get("dynamic_classes", [])
        label_cat = cls or f"unmapped:{cid}"
        gsig = Counter(_geom(x) for _, x in items)
        asig = Counter(_attrs_sig(x) for _, x in items)
        modal_g, modal_a = gsig.most_common(1)[0][0], asig.most_common(1)[0][0]
        rep_fi, rep = next((fi, x) for fi, x in items if _geom(x) == modal_g and _attrs_sig(x) == modal_a) \
            if any(_geom(x) == modal_g and _attrs_sig(x) == modal_a for _, x in items) else items[0]
        ti = TrackInfo(tid, label_cat, dynamic, len(items), [fi for fi, _ in items])
        cuboid = first["type"] == "cuboid"
        for fi, x in items:
            if _geom(x) != modal_g:
                ti.geom_deviating_frames.append(fi)
                d = _displacement(_geom(x), modal_g, cuboid)
                if d is None:
                    ti.max_displacement = None if ti.max_displacement is None else ti.max_displacement
                    ti._vertex_change = True  # type: ignore[attr-defined]
                elif ti.max_displacement is not None or not getattr(ti, "_vertex_change", False):
                    ti.max_displacement = max(ti.max_displacement or 0.0, d)
            if _attrs_sig(x) != modal_a:
                ti.attr_deviating_frames.append(fi)
        tracks[tid] = ti
        if cls is None:
            u = unmapped.setdefault(cid, {"tracks": 0, "types": Counter()})
            u["tracks"] += 1
            u["types"][first["type"]] += 1
        pts = [tuple(p) for p in rep.get("points", [])]
        if cuboid and rep.get("position"):
            p = rep["position"]
            pts = [(p["x"], p["y"], p["z"])]
        anns[tid] = Annotation(
            id=str(tid), category=label_cat, geometry_type=first["type"], points=pts,
            attributes=canon_attrs(cls, rep.get("attributes", {}), cmap) if cls else {},
            frame=rep_fi, track_id=tid,
            meta={
                "category_id": int(cid),
                "category_confidence": "dataset_schema" if cls else "unmapped",
                "schema_geometry_types": sorted(category_geometry_types[cid]),
                "schema_attributes": (schema_category or {}).get("attributes") or [],
            })
    laa = cmap.get("link_attribute_aliases", {})
    nlinks = 0
    for l in attrs.get("links", []):
        a, b = id_to_track.get(l["from_id"]), id_to_track.get(l["to_id"])
        nlinks += 1
        if a is None or b is None:
            # dangling reference: keep it visible to the relationship validator
            src = anns.get(a) if a is not None else None
            if src is not None:
                src.links.append(Link(str(l["to_id"]), {}))
            continue
        la = {laa.get(k, k): v for k, v in l.get("attributes", {}).items() if v is not None}
        anns[a].links.append(Link(str(b), la))
    for u in unmapped.values():
        u["types"] = dict(u["types"])
    return NormalizedLabel(list(anns.values()), tracks, len(frames), unmapped, nlinks,
                           sum(1 for f in frames if f.get("annotations")),
                           {cid: sorted(types) for cid, types in category_geometry_types.items()},
                           {cid: category["name"] for cid, category in schema_by_id.items()})
