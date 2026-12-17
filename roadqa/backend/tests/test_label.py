import unittest
from roadqa.segments_label import normalize_label
from roadqa.engine import run_checks


def ann(i, cat, typ, frame, **kw):
    d = {"id": i, "track_id": i, "category_id": cat, "type": typ, "index": frame, "is_keyframe": frame == 0,
         "attributes": kw.pop("attributes", {})}
    d.update(kw)
    return d


LL = {"lane_line_fill": "solid", "lane_line_color": "white", "lane_line_botts_dot": "no", "lane_line_estimation": "no"}
VLC = {"vlc_dot": "uni-directional", "vlc_conditional_type": ["none"], "temporary": "no", "estimation": "no"}
SCHEMA = {"task_attributes": {"categories": [
    {"id": 1, "name": "traffic_light"},
    {"id": 40, "name": "lane_line"},
    {"id": 44, "name": "virtual_lane_center"},
]}}


def label(n=4, vlc_attrs=None, lane_pts=None, links=None, extra=None):
    frames = []
    for f in range(n):
        a = [ann(1, 44, "polyline", f, points=[[0, 1, 1], [10, 1, 1]], attributes=dict(vlc_attrs or VLC)),
             ann(2, 40, "polyline", f, points=(lane_pts(f) if lane_pts else [[0, 0, 1], [10, 0, 1]]), attributes=dict(LL))]
        a += (extra(f) if extra else [])
        frames.append({"annotations": a})
    if links is None:
        links = [{"from_id": 1, "to_id": 2, "attributes": {"lane_line_passable": "no", "lane_line_side": "right"}},
                 {"from_id": 2, "to_id": 1, "attributes": {}}]
    return {"attributes": {"frames": frames, "links": links}}


def rules(rep): return {f["rule_id"] for f in rep["findings"]}


def go(lbl):
    n = normalize_label(lbl, dataset_schema=SCHEMA)
    return n, run_checks(n.annotations, None, None, n.tracks, n.n_frames, n.unmapped,
                         "loaded", n.category_geometry_types)


class TestLabel(unittest.TestCase):
    def test_clean_label_has_no_findings_and_aliases_apply(self):
        n, r = go(label())
        self.assertEqual(r["findings"], [])
        v = next(a for a in n.annotations if a.category == "virtual_lane_center")
        self.assertEqual(v.attributes["DoT"], "uni-directional")
        self.assertEqual(v.attributes["conditional_type"], "none")  # single-item list unwrapped
        self.assertEqual(v.links[0].attributes["passable"], "no")   # link alias

    def test_all_null_vlc_is_flagged(self):
        nulls = {k: None for k in VLC}
        _, r = go(label(vlc_attrs=nulls))
        self.assertIn("STR-004", rules(r))

    def test_missing_link_attrs_and_reverse(self):
        links = [{"from_id": 1, "to_id": 2, "attributes": {}}]
        _, r = go(label(links=links))
        self.assertIn("REL-010", rules(r))
        self.assertNotIn("REL-030", rules(r))

    def test_traffic_light_attr_on_lane_link_flagged(self):
        links = [{"from_id": 1, "to_id": 2, "attributes": {"lane_line_passable": "no", "lane_line_side": "left",
                                                             "estimated_TLtoVLC": "no"}},
                 {"from_id": 2, "to_id": 1, "attributes": {}}]
        _, r = go(label(links=links))
        self.assertIn("REL-014", rules(r))

    def test_dangling_link_target(self):
        links = [{"from_id": 1, "to_id": 99, "attributes": {}}]
        _, r = go(label(links=links))
        self.assertIn("REL-001", rules(r))

    def test_temporal_drift_and_single_frame_track(self):
        drift = lambda f: [[0, 0, 1], [10, 0.5 if f == 2 else 0, 1]]
        _, r = go(label(n=6, lane_pts=drift))
        self.assertIn("TMP-002", rules(r))
        _, r = go(label(n=40, extra=lambda f: [ann(3, 40, "polyline", f, points=[[0, 3, 1], [5, 3, 1]],
                                                     attributes=dict(LL))] if f == 5 else []))
        self.assertIn("TMP-001", rules(r))

    def test_unmapped_category_reported_not_validated(self):
        n, r = go(label(extra=lambda f: [ann(5, 18, "cuboid", f, position={"x": 1, "y": 2, "z": 3})]))
        self.assertIn("MAP-001", rules(r))
        self.assertNotIn("STR-002", rules(r))

    def test_category_mapping_requires_dataset_schema(self):
        n = normalize_label(label())
        vlc = next(a for a in n.annotations if a.track_id == 1)
        self.assertEqual(vlc.category, "unmapped:44")
        n = normalize_label(label(), dataset_schema=SCHEMA)
        vlc = next(a for a in n.annotations if a.track_id == 1)
        self.assertEqual(vlc.category, "virtual_lane_center")

    def test_category_one_polyline_requires_schema_before_classification(self):
        lbl = {"attributes": {"frames": [
            {"annotations": [ann(7, 1, "polyline", 0, points=[[0, 0, 0], [1, 0, 0]])]}
        ], "links": []}}
        unmapped = normalize_label(lbl)
        report = run_checks(unmapped.annotations, tracks=unmapped.tracks, n_frames=unmapped.n_frames,
                            unmapped=unmapped.unmapped,
                            category_geometry_types=unmapped.category_geometry_types)
        self.assertEqual(unmapped.annotations[0].category, "unmapped:1")
        self.assertNotIn("STR-003", rules(report))

        schema = {"task_attributes": {"categories": [{"id": 1, "name": "traffic_light"}]}}
        n = normalize_label(lbl, dataset_schema=schema)
        report = run_checks(n.annotations, tracks=n.tracks, n_frames=n.n_frames,
                            schema_status="loaded", category_geometry_types=n.category_geometry_types,
                            category_names=n.category_names)
        self.assertEqual(n.annotations[0].category, "traffic_light")
        self.assertEqual(n.category_geometry_types["1"], ["polyline"])
        self.assertEqual(report["dataset_categories"], [{"id": "1", "name": "traffic_light"}])
        self.assertIn("STR-003", rules(report))

    def test_dynamic_traffic_light_attrs_not_flagged(self):
        def tl(f):
            return [ann(7, 1, "cuboid", f, position={"x": 1, "y": 2, "z": 3},
                        attributes={"bulb_1_state": "red" if f % 2 else "green"})]
        _, r = go(label(extra=tl))
        self.assertNotIn("TMP-003", rules(r))


if __name__ == "__main__":
    unittest.main()
