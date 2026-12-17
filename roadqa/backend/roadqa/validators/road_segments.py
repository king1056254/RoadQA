from __future__ import annotations

from ..geometry import point_on_segment, polygons_overlap, ring, segments_cross
from ..models import Annotation, Finding


def validate_road_segments(anns: list[Annotation]) -> list[Finding]:
    out: list[Finding] = []
    segments = [a for a in anns if a.category == "road_segment" and a.geometry_type == "polygon"]
    for i, first in enumerate(segments):
        for second in segments[i + 1:]:
            if polygons_overlap(first.points, second.points):
                out.append(Finding(
                    "SEG-001", "error", "failed", "Road segment polygons overlap",
                    first.id, first.category, {"other_segment": second.id}, "manual s11",
                ))

    boundaries = [(segment, ring(segment.points)) for segment in segments]
    for annotation in anns:
        if annotation.geometry_type != "polyline" or annotation.category == "virtual_lane_center":
            continue
        line = [tuple(point[:2]) for point in annotation.points]
        if len(line) < 2:
            continue
        for segment, boundary in boundaries:
            crosses = any(
                segments_cross(line[i], line[i + 1], boundary[j], boundary[(j + 1) % len(boundary)])
                for i in range(len(line) - 1)
                for j in range(len(boundary))
            )
            has_internal_boundary_vertex = any(
                any(point_on_segment(line[i], boundary[j], boundary[(j + 1) % len(boundary)])
                    for j in range(len(boundary)))
                for i in range(1, len(line) - 1)
            )
            if crosses or has_internal_boundary_vertex:
                out.append(Finding(
                    "SEG-002", "error", "failed",
                    "Polyline crosses a road-segment boundary without being split",
                    annotation.id, annotation.category, {"road_segment_id": segment.id}, "manual s4.3, s11",
                ))
                break
    return out
