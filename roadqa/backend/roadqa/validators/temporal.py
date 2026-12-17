from __future__ import annotations
from ..models import Finding


def validate_temporal(tracks: dict, n_frames: int, min_presence: float = 0.05, tol_m: float = 0.05) -> list[Finding]:
    """tracks: track_id -> TrackInfo (see segments_label). Static map features should not drift between frames."""
    out: list[Finding] = []
    if n_frames < 2:
        return out
    for tid, t in tracks.items():
        aid = str(tid)
        if t.frames_present <= max(1, int(n_frames * min_presence)):
            out.append(Finding("TMP-001", "warning", "needs_review",
                               f"Present in only {t.frames_present} of {n_frames} frames", aid, t.category,
                               {"frames": t.present_frames[:10]}))
        if t.geom_deviating_frames:
            big = t.max_displacement is None or t.max_displacement > tol_m
            out.append(Finding("TMP-002", "warning" if big else "info", "needs_review" if big else "warning",
                               f"Geometry differs from its usual shape in {len(t.geom_deviating_frames)} frame(s)"
                               + (f", up to {t.max_displacement:.2f} m" if t.max_displacement is not None
                                  else " (vertex count changes)"),
                               aid, t.category,
                               {"frames": t.geom_deviating_frames[:10], "max_displacement_m": t.max_displacement}))
        if t.attr_deviating_frames and not t.dynamic:
            out.append(Finding("TMP-003", "warning", "needs_review",
                               f"Attributes differ from their usual values in {len(t.attr_deviating_frames)} frame(s)",
                               aid, t.category, {"frames": t.attr_deviating_frames[:10]}))
    return out
