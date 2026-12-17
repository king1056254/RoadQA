from __future__ import annotations
from dataclasses import dataclass, field, asdict
from typing import Any

SEVERITIES = ("info", "warning", "error", "critical")
# Outcome classes required by the master prompt (Section 8)
STATUSES = ("failed", "warning", "needs_review", "unverified")


@dataclass
class Link:
    target_id: str
    attributes: dict[str, Any] = field(default_factory=dict)


@dataclass
class Annotation:
    """Normalised annotation. The Segments.ai adapter maps real payloads into this."""
    id: str
    category: str
    geometry_type: str  # polyline | polygon | cuboid | point | none
    points: list[tuple[float, ...]] = field(default_factory=list)
    attributes: dict[str, Any] = field(default_factory=dict)
    links: list[Link] = field(default_factory=list)
    frame: int | None = None
    track_id: int | None = None
    meta: dict[str, Any] = field(default_factory=dict)


@dataclass
class Finding:
    rule_id: str
    severity: str
    status: str
    message: str
    annotation_id: str | None = None
    category: str | None = None
    evidence: dict[str, Any] = field(default_factory=dict)
    source_ref: str = ""  # manual section the rule comes from

    def to_dict(self) -> dict[str, Any]:
        result = asdict(self)
        result["status_label"] = {
            "failed": "FAIL",
            "warning": "WARNING",
            "needs_review": "NEEDS REVIEW",
            "unverified": "NEEDS REVIEW",
        }.get(self.status, self.status.upper())
        return result


def annotation_from_dict(d: dict[str, Any]) -> Annotation:
    return Annotation(
        id=str(d.get("id", "")),
        category=str(d.get("category", "")),
        geometry_type=str(d.get("geometry_type", "none")),
        points=[tuple(p) for p in d.get("points", [])],
        attributes=dict(d.get("attributes", {})),
        links=[Link(str(l.get("target_id", "")), dict(l.get("attributes", {})))
               for l in d.get("links", [])],
        frame=d.get("frame"),
        track_id=d.get("track_id"),
        meta=dict(d.get("meta", {})),
    )
