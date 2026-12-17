"""Parse a Segments.ai *sample* JSON (sensor data, not labels) into a safe context object.

Signed/pre-signed URLs in the payload are dropped on purpose: they grant access to storage
and must never be logged, stored in SQLite or sent to the browser.
"""
from __future__ import annotations
from dataclasses import dataclass, field
from typing import Any
import math


@dataclass
class SampleContext:
    uuid: str
    name: str
    n_frames: int
    cameras: list[str]
    ego_positions: list[tuple[float, float, float]]
    tile_bounds: tuple[float, float, float, float] | None  # xmin, ymin, xmax, ymax (world XY)
    height_map: dict[str, Any] | None = None  # encoding/offset/scale only, no URL
    metadata: dict[str, Any] = field(default_factory=dict)

    def to_public(self) -> dict[str, Any]:
        d = dict(self.__dict__)
        d["ego_positions"] = f"{len(self.ego_positions)} poses"
        return d


def parse_sample(d: dict[str, Any]) -> SampleContext:
    attrs = d.get("attributes", {})
    frames = attrs.get("frames", [])
    cams: list[str] = []
    ego = []
    for f in frames:
        for im in f.get("images", []):
            n = im.get("name")
            if n and n not in cams:
                cams.append(n)
        p = f.get("ego_pose", {}).get("position")
        if p:
            ego.append((p["x"], p["y"], p["z"]))
    bounds = hm = None
    ortho = attrs.get("ortho_images") or []
    if ortho:
        c = ortho[0].get("corners", {})
        xs = [v["x"] for v in c.values()]
        ys = [v["y"] for v in c.values()]
        if xs and ys:
            bounds = (min(xs), min(ys), max(xs), max(ys))
        h = ortho[0].get("height_map") or {}
        hm = {k: h[k] for k in ("encoding", "offset", "scale") if k in h} or None
    return SampleContext(d.get("uuid", ""), d.get("name", ""), len(frames), cams, ego, bounds, hm,
                         dict(d.get("metadata", {})))


def ego_min_distance(ctx: SampleContext, x: float, y: float) -> float | None:
    if not ctx.ego_positions:
        return None
    return min(math.hypot(x - p[0], y - p[1]) for p in ctx.ego_positions)
