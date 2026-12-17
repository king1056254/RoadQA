from __future__ import annotations
from ..models import Annotation, Finding
from ..ruleset import is_yesno

GUIDES_LANE = {"lane_line"}
GUIDES_EDGE = {"road_edge", "curb", "barrier"}


def validate_relationships(anns: list[Annotation], rs: dict) -> list[Finding]:
    out: list[Finding] = []
    by_id = {a.id: a for a in anns}
    incoming = {l.target_id for a in anns for l in a.links}
    lr = rs["link_rules"]
    for a in anns:
        seen = set()
        for l in a.links:
            if l.target_id in seen:
                out.append(Finding("REL-002", "warning", "warning",
                                   f"Duplicate link to {l.target_id}", a.id, a.category))
            seen.add(l.target_id)
            t = by_id.get(l.target_id)
            if t is None:
                out.append(Finding("REL-001", "error", "failed",
                                   f"Link target '{l.target_id}' does not exist", a.id, a.category,
                                   {"target": l.target_id}))
                continue
            if t.id == a.id:
                out.append(Finding("REL-003", "error", "failed", "Annotation links to itself", a.id, a.category))
            if a.category == "virtual_lane_center":
                if t.category in GUIDES_LANE:
                    rule, key = lr["vlc_to_lane_line"], "REL-010"
                elif t.category in GUIDES_EDGE:
                    rule, key = lr["vlc_to_road_edge_like"], "REL-011"
                elif t.category == "virtual_lane_center":
                    continue
                else:
                    continue
                for r in rule["required"]:
                    if r not in l.attributes:
                        out.append(Finding(key, "error", "failed",
                                           f"VLC link to {t.category} missing '{r}'", a.id, a.category,
                                           {"target": t.id, "attribute": r}, "manual s12.1"))
                for r in rule.get("forbidden", []):
                    if r in l.attributes:
                        out.append(Finding("REL-013", "error", "failed",
                                           f"VLC link to {t.category} must not carry '{r}'",
                                           a.id, a.category,
                                           {"target": t.id, "attribute": r}, "manual s12.1"))
                allowed = set(rule["required"]) | set(rule.get("forbidden", []))
                for r in sorted(set(l.attributes) - allowed):
                    out.append(Finding("REL-014", "warning", "needs_review",
                                       f"Unexpected link attribute '{r}' on VLC->{t.category} link",
                                       a.id, a.category, {"target": t.id, "attribute": r}))
                side = l.attributes.get("lane_line_side")
                if side is not None and side not in rule["side_values"]:
                    out.append(Finding(key, "error", "failed", f"Invalid lane_line_side {side!r}",
                                       a.id, a.category, source_ref="manual s12.1"))
                if side is not None and a.attributes.get("DoT") in {"bi-directional", "reversible"} and side != "other":
                    out.append(Finding(key, "error", "failed",
                                       "lane_line_side must be 'other' for bi-directional or reversible VLCs",
                                       a.id, a.category, {"target": t.id, "actual": side}, "manual s12.1"))
                if side == "other" and a.attributes.get("DoT") == "uni-directional":
                    out.append(Finding(key, "error", "failed",
                                       "lane_line_side cannot be 'other' for a uni-directional VLC",
                                       a.id, a.category, {"target": t.id}, "manual s12.1"))
                p = l.attributes.get("passable")
                if p is not None and not is_yesno(p):
                    out.append(Finding(key, "error", "failed", f"Invalid passable {p!r}",
                                       a.id, a.category, source_ref="manual s12.1"))
                if (lr.get("passable_fill_consistency_enabled", False)
                        and t.category == "lane_line" and p is not None and is_yesno(p)):
                    fill = t.attributes.get("fill")
                    yes = p in (True, "yes", "true", "Yes", "YES")
                    expected = None
                    if fill in ("dashed", "short_dashed"):
                        expected = True
                    elif fill == "solid":
                        expected = False
                    elif fill == "double_dashed_solid" and a.attributes.get("DoT") == "bi-directional":
                        expected = True
                    if expected is not None and yes != expected:
                        expected_word = "yes" if expected else "no"
                        out.append(Finding("REL-012", "error", "failed",
                                           f"passable must be {expected_word} for a {fill} lane line",
                                           a.id, a.category,
                                           {"target": t.id, "fill": fill, "expected": expected_word,
                                            "actual": "yes" if yes else "no"}, "manual s12.1"))
        if a.category == "virtual_lane_center":
            guided = any(by_id.get(l.target_id) and by_id[l.target_id].category in GUIDES_LANE | GUIDES_EDGE
                         for l in a.links)
            if not guided:
                if not a.links and a.id not in incoming:
                    out.append(Finding("REL-020", "warning", "needs_review",
                                       "VLC has no links at all", a.id, a.category, source_ref="manual s12.1"))
                else:
                    out.append(Finding("REL-021", "info", "warning",
                                       "VLC has no lane line / road edge link (normal for intersection VLCs; "
                                       "check if it is not one)", a.id, a.category, source_ref="manual s12.1"))
    return out


def _intersection_linked_ids(anns: list[Annotation], by_id: dict[str, Annotation]) -> set[str]:
    linked: set[str] = set()
    for source in anns:
        for link in source.links:
            target = by_id.get(link.target_id)
            if target is None:
                continue
            if source.category == "intersection":
                linked.add(target.id)
            if target.category == "intersection":
                linked.add(source.id)
    return linked


def validate_vlc_connectivity(anns: list[Annotation], rs: dict) -> list[Finding]:
    out: list[Finding] = []
    by_id = {annotation.id: annotation for annotation in anns}
    intersection_linked = _intersection_linked_ids(anns, by_id)
    allowed = {tuple(pair) for pair in rs["link_rules"].get("conditional_vlc_connections", [])}
    vlcs = [annotation for annotation in anns if annotation.category == "virtual_lane_center"]
    for vlc in vlcs:
        neighbor_links = [link for link in vlc.links
                          if by_id.get(link.target_id) is not None
                          and by_id[link.target_id].category == "virtual_lane_center"]
        intersection = vlc.id in intersection_linked
        if neighbor_links and not intersection and not any(
            link.target_id in intersection_linked for link in neighbor_links
        ):
            out.append(Finding("REL-040", "warning", "needs_review",
                               "VLC-to-VLC link has no linked intersection context",
                               vlc.id, vlc.category, {"targets": [link.target_id for link in neighbor_links]},
                               "manual s12.1"))
        if intersection and len({link.target_id for link in neighbor_links}) < 2:
            out.append(Finding("REL-041", "error", "failed",
                               "Intersection VLC must link to the VLC before and after the intersection",
                               vlc.id, vlc.category,
                               {"neighbor_targets": [link.target_id for link in neighbor_links]}, "manual s12"))
        for link in neighbor_links:
            target = by_id[link.target_id]
            if link.attributes:
                out.append(Finding("REL-042", "warning", "needs_review",
                                   "VLC-to-VLC connection has link attributes not described by the manual",
                                   vlc.id, vlc.category, {"target": target.id,
                                                         "attributes": sorted(link.attributes)},
                                   "manual s12"))
            source_type = vlc.attributes.get("conditional_type")
            target_type = target.attributes.get("conditional_type")
            if source_type is None or target_type is None:
                continue
            pair = (source_type, target_type)
            if "shared_transit" in pair:
                out.append(Finding("REL-043", "warning", "needs_review",
                                   "shared_transit connection rules are not specified in the supplied manual",
                                   vlc.id, vlc.category, {"target": target.id, "types": list(pair)},
                                   "manual s8.4"))
            elif pair not in allowed:
                out.append(Finding("REL-043", "error", "failed",
                                   f"Conditional VLC connection {source_type!r} to {target_type!r} is not allowed",
                                   vlc.id, vlc.category, {"target": target.id, "types": list(pair)},
                                   "manual s8.4"))
    return out


def validate_signal_links(anns: list[Annotation]) -> list[Finding]:
    out: list[Finding] = []
    by_id = {annotation.id: annotation for annotation in anns}
    intersection_linked = _intersection_linked_ids(anns, by_id)
    for annotation in anns:
        if annotation.category == "traffic_light":
            for link in annotation.links:
                target = by_id.get(link.target_id)
                if target is None:
                    continue
                if target.category != "virtual_lane_center":
                    out.append(Finding("REL-050", "error", "failed",
                                       "Traffic lights link to the VLCs they control",
                                       annotation.id, annotation.category, {"target": target.id},
                                       "manual s12.2"))
                    continue
                estimated = link.attributes.get("estimated_TLtoVLC")
                if estimated is None or not is_yesno(estimated):
                    out.append(Finding("REL-051", "error", "failed",
                                       "Traffic light to VLC link requires estimated_TLtoVLC=yes or no",
                                       annotation.id, annotation.category, {"target": target.id},
                                       "manual s12.2"))
                elif target.id in intersection_linked and estimated not in (False, "no", "No", "NO"):
                    out.append(Finding("REL-051", "error", "failed",
                                       "estimated_TLtoVLC must be no for an intersection VLC",
                                       annotation.id, annotation.category, {"target": target.id},
                                       "manual s12.2"))
                elif target.id not in intersection_linked and estimated not in (True, "yes", "Yes", "YES"):
                    out.append(Finding("REL-051", "error", "failed",
                                       "estimated_TLtoVLC must be yes for a non-intersection VLC",
                                       annotation.id, annotation.category, {"target": target.id},
                                       "manual s12.2"))
        elif annotation.category == "traffic_sign":
            sign_type = annotation.attributes.get("traffic_sign_type")
            for link in annotation.links:
                target = by_id.get(link.target_id)
                if target is None:
                    continue
                expected = "crosswalk" if sign_type == "pedestrian_sign" else "virtual_lane_center"
                if target.category != expected:
                    out.append(Finding("REL-052", "error", "failed",
                                       f"{sign_type or 'Traffic sign'} link must target {expected}",
                                       annotation.id, annotation.category, {"target": target.id},
                                       "manual s12.3"))
    return out


def validate_reverse_links(anns: list[Annotation], rs: dict) -> list[Finding]:
    """For category pairs in link_rules.reverse_expected, a link A->B must have a matching B->A and vice versa."""
    out: list[Finding] = []
    link_rules = rs["link_rules"]
    if not link_rules.get("reverse_validation_enabled", False):
        return out
    by_id = {a.id: a for a in anns}
    have = {(a.id, l.target_id) for a in anns for l in a.links}
    for ca, cb in link_rules.get("reverse_expected", []):
        for a in anns:
            for l in a.links:
                t = by_id.get(l.target_id)
                if t is None:
                    continue
                if {a.category, t.category} == {ca, cb} and (t.id, a.id) not in have:
                    out.append(Finding("REL-030", "warning", "needs_review",
                                       f"Link {a.category} {a.id} -> {t.category} {t.id} has no reverse link",
                                       a.id, a.category, {"target": t.id, "reverse_missing": [t.id, a.id]},
                                       "explicitly configured project rule"))
    return out
