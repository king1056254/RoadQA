from __future__ import annotations

from ..geometry import point_in_polygon, polygons_overlap, ring, segments_cross
from ..models import Annotation, Finding

GROUND_ZONE = "ground_return_label_zone"
NO_LABEL_ZONES = {"no_label_zone", "no_label_zone_ltd"}


def _geometry_intersects_zone(annotation: Annotation, zone: Annotation) -> bool:
    if annotation.geometry_type not in {"polyline", "polygon"}:
        return False
    points = [tuple(point[:2]) for point in annotation.points]
    zone_points = ring(zone.points)
    if not points or len(zone_points) < 3:
        return False
    if any(point_in_polygon(point, zone_points, include_boundary=False) for point in points):
        return True
    if annotation.geometry_type == "polygon" and polygons_overlap(points, zone_points):
        return True
    line = points if annotation.geometry_type == "polyline" else points + [points[0]]
    return any(
        segments_cross(line[i], line[i + 1], zone_points[j], zone_points[(j + 1) % len(zone_points)])
        for i in range(len(line) - 1)
        for j in range(len(zone_points))
    )


def validate_zones(anns: list[Annotation]) -> list[Finding]:
    out: list[Finding] = []
    ground_zones = [a for a in anns if a.category == GROUND_ZONE and a.geometry_type == "polygon"]
    no_zones = [a for a in anns if a.category in NO_LABEL_ZONES and a.geometry_type == "polygon"]
    if len(ground_zones) > 1:
        out.append(Finding(
            "ZONE-001", "error", "failed", "Ground Return Label Zone must be one polygon",
            category=GROUND_ZONE, evidence={"count": len(ground_zones)}, source_ref="manual s5.1",
        ))
    if no_zones and not ground_zones:
        out.append(Finding(
            "ZONE-002", "warning", "needs_review",
            "No Label Zone cannot be checked because the Ground Return Label Zone is missing",
            category="no_label_zone", source_ref="manual s5.2",
        ))
    for zone in no_zones:
        if ground_zones and any(
            not point_in_polygon(point, ground_zones[0].points, include_boundary=True)
            for point in zone.points
        ):
            out.append(Finding(
                "ZONE-002", "error", "failed", "No Label Zone extends outside the Ground Return Label Zone",
                zone.id, zone.category, {"ground_zone_id": ground_zones[0].id}, "manual s5.2",
            ))
        for annotation in anns:
            if annotation.id == zone.id or annotation.category in NO_LABEL_ZONES:
                continue
            if _geometry_intersects_zone(annotation, zone):
                out.append(Finding(
                    "ZONE-003", "error", "failed",
                    "Polyline or polygon annotation lies inside or crosses a No Label Zone",
                    annotation.id, annotation.category, {"no_label_zone_id": zone.id}, "manual s5.2",
                ))
    return out
