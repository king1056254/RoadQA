from __future__ import annotations
from ..models import Annotation, Finding
from ..geometry import (polygon_self_intersects, polyline_self_intersects,
                        polygon_area, segment_lengths, ring)


def validate_geometry(anns: list[Annotation], rs: dict) -> list[Finding]:
    out: list[Finding] = []
    for a in anns:
        if a.geometry_type not in ("polyline", "polygon"):
            continue
        pts = a.points
        need = 2 if a.geometry_type == "polyline" else 3
        if len(ring(pts) if a.geometry_type == "polygon" else pts) < need:
            out.append(Finding("GEO-001", "error", "failed",
                               f"{a.geometry_type} has too few vertices", a.id, a.category,
                               {"vertices": len(pts)}))
            continue
        if any(len(p) < 2 or any(c != c for c in p) for p in pts):
            out.append(Finding("GEO-002", "error", "failed", "Malformed or NaN vertex", a.id, a.category))
            continue
        dup = sum(1 for i in range(len(pts) - 1) if tuple(pts[i]) == tuple(pts[i + 1]))
        if dup:
            out.append(Finding("GEO-003", "warning", "warning",
                               f"{dup} consecutive duplicate vertices", a.id, a.category, {"count": dup}))
        if a.geometry_type == "polygon":
            if polygon_self_intersects(pts):
                out.append(Finding("GEO-004", "error", "failed", "Polygon self-intersects", a.id, a.category))
            elif polygon_area(pts) == 0:
                out.append(Finding("GEO-005", "error", "failed", "Polygon has zero area", a.id, a.category))
        else:
            if polyline_self_intersects(pts):
                out.append(Finding("GEO-006", "warning", "needs_review",
                                   "Polyline crosses itself (loops are valid only for e.g. cul-de-sacs)",
                                   a.id, a.category, source_ref="manual s8.5"))
            if a.category == "virtual_lane_center" and len(pts) > 2:
                L = [l for l in segment_lengths(pts) if l > 0]
                if L and max(L) / min(L) > 200:
                    out.append(Finding("GEO-007", "info", "needs_review",
                                       "Very uneven segment lengths", a.id, a.category))
    return out
