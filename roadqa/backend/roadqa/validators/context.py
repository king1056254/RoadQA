from __future__ import annotations
from ..models import Annotation, Finding
from ..sample import SampleContext, ego_min_distance


def validate_in_tile(anns: list[Annotation], ctx: SampleContext, margin: float = 1.0) -> list[Finding]:
    """Annotations must lie inside the ortho tile footprint (world XY). Flags only; never edits."""
    out: list[Finding] = []
    if ctx.tile_bounds is None:
        return [Finding("CTX-000", "info", "unverified", "Sample has no ortho tile; bounds not checked")]
    x0, y0, x1, y1 = ctx.tile_bounds
    for a in anns:
        if a.geometry_type not in ("polyline", "polygon") or not a.points:
            continue
        bad = [p for p in a.points if not (x0 - margin <= p[0] <= x1 + margin and y0 - margin <= p[1] <= y1 + margin)]
        if bad:
            out.append(Finding("CTX-001", "error", "failed",
                               f"{len(bad)} of {len(a.points)} vertices lie outside the tile footprint",
                               a.id, a.category, {"tile": ctx.tile_bounds, "first_bad": list(bad[0][:2])}))
        if a.category == "ground_return_label_zone":
            far = [ego_min_distance(ctx, p[0], p[1]) for p in a.points]
            far = [f for f in far if f is not None]
            if far and max(far) > 60:
                out.append(Finding("CTX-002", "warning", "needs_review",
                                   f"Label zone vertex is {max(far):.0f} m from the nearest Ego pose (manual: 50-60 m max)",
                                   a.id, a.category, {"max_m": round(max(far), 1)}, "manual s5.1"))
    return out
