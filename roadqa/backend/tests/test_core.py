import unittest, sqlite3
from copy import deepcopy
from roadqa.models import annotation_from_dict as A
from roadqa.engine import run_checks
from roadqa.db import connect, save_inspection
from roadqa.geometry import polygon_self_intersects, polygons_overlap
from roadqa.validators.road_segments import validate_road_segments
from roadqa.validators.zones import validate_zones
from roadqa.validators.relationship import validate_vlc_connectivity
from roadqa.ruleset import load_ruleset
from roadqa.validators.relationship import validate_reverse_links


def ll(id, **attrs):
    base = {"fill": "solid", "color": "white", "botts_dots": "no", "estimation": "no"}
    base.update(attrs)
    return {"id": id, "category": "lane_line", "geometry_type": "polyline",
            "points": [[0, 0], [10, 0]], "attributes": base}


def vlc(id, links):
    return {"id": id, "category": "virtual_lane_center", "geometry_type": "polyline",
            "points": [[0, 1], [10, 1]], "links": links,
            "attributes": {"DoT": "uni-directional", "conditional_type": "none", "temporary": "no"}}


def rules(rep): return {f["rule_id"] for f in rep["findings"]}


class T(unittest.TestCase):
    def run_(self, items, batch=None):
        return run_checks([A(i) for i in items], batch)

    def test_clean_input_is_never_PASSED_while_checks_unimplemented(self):
        r = self.run_([ll("a")])
        self.assertEqual(r["findings"], [])
        self.assertEqual(r["verdict"], "NOT IMPLEMENTED")
        self.assertTrue(r["checks_not_implemented"])

    def test_missing_and_invalid_attributes(self):
        x = ll("a"); del x["attributes"]["color"]; x["attributes"]["fill"] = "wavy"
        r = self.run_([x])
        self.assertIn("STR-004", rules(r)); self.assertIn("STR-005", rules(r))
        self.assertEqual(r["verdict"], "FAIL")

    def test_fill_other_needs_confirmation(self):
        self.assertIn("STR-006", rules(self.run_([ll("a", fill="other")])))

    def test_unknown_category_and_duplicate_ids(self):
        r = self.run_([{"id": "1", "category": "zebra"}, ll("2"), ll("2")])
        self.assertIn("STR-002", rules(r)); self.assertIn("STR-001", rules(r))

    def test_wrong_geometry_type(self):
        x = ll("a"); x["geometry_type"] = "polygon"
        self.assertIn("STR-003", rules(self.run_([x])))

    def test_bowtie_polygon(self):
        self.assertTrue(polygon_self_intersects([(0, 0), (2, 2), (2, 0), (0, 2)]))
        self.assertFalse(polygon_self_intersects([(0, 0), (2, 0), (2, 2), (0, 2)]))
        z = {"id": "z", "category": "crosswalk", "geometry_type": "polygon",
             "points": [[0, 0], [2, 2], [2, 0], [0, 2]], "attributes": {"surface": "flat", "estimation": "no"}}
        self.assertIn("GEO-004", rules(self.run_([z])))

    def test_road_segment_overlap_and_unsplit_polyline(self):
        first = {"id": "r1", "category": "road_segment", "geometry_type": "polygon",
                 "points": [[0, 0], [2, 0], [2, 2], [0, 2]]}
        second = {"id": "r2", "category": "road_segment", "geometry_type": "polygon",
                  "points": [[1, 1], [3, 1], [3, 3], [1, 3]]}
        line = {"id": "l", "category": "lane_line", "geometry_type": "polyline",
                "points": [[-1, 1], [3, 1]]}
        findings = validate_road_segments([A(first), A(second), A(line)])
        self.assertEqual({finding.rule_id for finding in findings}, {"SEG-001", "SEG-002"})
        touching = [[2, 0], [4, 0], [4, 2], [2, 2]]
        self.assertFalse(polygons_overlap(first["points"], touching))

    def test_no_label_zone_must_be_inside_ground_zone_and_empty(self):
        ground = A({"id": "g", "category": "ground_return_label_zone", "geometry_type": "polygon",
                    "points": [[0, 0], [10, 0], [10, 10], [0, 10]]})
        no_label = A({"id": "n", "category": "no_label_zone", "geometry_type": "polygon",
                      "points": [[3, 3], [7, 3], [7, 7], [3, 7]]})
        line = A({"id": "l", "category": "lane_line", "geometry_type": "polyline",
                  "points": [[1, 5], [9, 5]]})
        self.assertEqual({f.rule_id for f in validate_zones([ground, no_label, line])}, {"ZONE-003"})

    def test_intersection_vlc_requires_two_neighbor_links(self):
        intersection = A({"id": "i", "category": "intersection", "geometry_type": "polygon",
                          "points": [[0, 0], [4, 0], [4, 4], [0, 4]],
                          "attributes": {"type": "none"}})
        center = A(vlc("center", [{"target_id": "i", "attributes": {}},
                                  {"target_id": "approach", "attributes": {}}]))
        approach = A(vlc("approach", []))
        findings = validate_vlc_connectivity([intersection, center, approach], load_ruleset())
        self.assertIn("REL-041", {f.rule_id for f in findings})

    def test_vlc_link_rules(self):
        edge = {"id": "e", "category": "curb", "geometry_type": "polyline", "points": [[0, 2], [10, 2]],
                "attributes": {"ped_crossing": "no", "estimation": "no"}}
        good = vlc("v", [{"target_id": "a", "attributes": {"passable": "no", "lane_line_side": "right"}},
                         {"target_id": "e", "attributes": {"lane_line_side": "left"}}])
        a_back = ll("a"); a_back["links"] = [{"target_id": "v", "attributes": {}}]
        r = self.run_([a_back, edge, good])
        self.assertEqual([f for f in r["findings"] if f["rule_id"].startswith("REL")], [])
        self.assertNotIn("REL-030", rules(self.run_([ll("a"), edge, good])))
        bad = vlc("v", [{"target_id": "a", "attributes": {"lane_line_side": "right"}},
                        {"target_id": "e", "attributes": {"passable": "yes", "lane_line_side": "left"}},
                        {"target_id": "ghost", "attributes": {}}])
        rr = rules(self.run_([ll("a"), edge, bad]))
        self.assertTrue({"REL-010", "REL-013", "REL-001"} <= rr)

    def test_passable_vs_fill(self):
        v = vlc("v", [{"target_id": "a", "attributes": {"passable": "yes", "lane_line_side": "left"}}])
        self.assertIn("REL-012", rules(self.run_([ll("a", fill="solid"), v])))

    def test_reverse_links_only_run_when_explicitly_enabled(self):
        annotations = [A(ll("a")), A(vlc("v", [{"target_id": "a", "attributes": {
            "passable": "no", "lane_line_side": "left"}}]))]
        rs = deepcopy(load_ruleset())
        self.assertEqual(validate_reverse_links(annotations, rs), [])
        rs["link_rules"]["reverse_validation_enabled"] = True
        rs["link_rules"]["reverse_expected"] = [["virtual_lane_center", "lane_line"]]
        self.assertIn("REL-030", {f.rule_id for f in validate_reverse_links(annotations, rs)})

    def test_curb_passable_is_invalid_per_manual(self):
        edge = {"id": "e", "category": "curb", "geometry_type": "polyline",
                "points": [[0, 0], [1, 0]], "attributes": {}}
        v = vlc("v", [{"target_id": "e", "attributes": {
            "passable": "yes", "lane_line_side": "left"}}])
        report = self.run_([edge, v])
        self.assertIn("REL-013", rules(report))
        self.assertNotIn("REL-015", rules(report))

    def test_vlc_without_links_flagged(self):
        self.assertIn("REL-020", rules(self.run_([vlc("v", [])])))

    def test_batch_dependent_attribute(self):
        s = {"id": "s", "category": "parking_stall", "geometry_type": "polygon",
             "points": [[0, 0], [2, 0], [2, 5], [0, 5]], "attributes": {"type": "none", "occupancy": "free"}}
        self.assertNotIn("STR-004", rules(self.run_([s], batch=90)))
        self.assertIn("STR-004", rules(self.run_([s], batch=110)))
        self.assertIn("STR-010", rules(self.run_([s], batch=None)))

    def test_db_roundtrip(self):
        con = connect(":memory:")
        try:
            rep = self.run_([ll("a", fill="wavy")])
            iid = save_inspection(con, rep)
            n = con.execute("SELECT COUNT(*) FROM findings WHERE inspection_id=?", (iid,)).fetchone()[0]
            self.assertEqual(n, len(rep["findings"]))
            with self.assertRaises(sqlite3.IntegrityError):
                con.execute("INSERT INTO findings(inspection_id,rule_id,severity,status,message) VALUES(?,?,?,?,?)",
                            (iid, "X", "bogus", "failed", "m"))
        finally:
            con.close()


if __name__ == "__main__":
    unittest.main()


class TestSampleContext(unittest.TestCase):
    SAMPLE = {"uuid": "u", "name": "n", "attributes": {
        "frames": [{"pcd": {"url": "https://x/secret?sig=1", "signed_url": "https://x/secret?sig=2"},
                    "images": [{"name": "cam_a", "signed_url": "https://x/s"}],
                    "ego_pose": {"position": {"x": 0, "y": 0, "z": 0}}}],
        "ortho_images": [{"signed_url": "https://x/s", "corners": {
            "top_left": {"x": -10, "y": 10}, "top_right": {"x": 10, "y": 10},
            "bottom_right": {"x": 10, "y": -10}, "bottom_left": {"x": -10, "y": -10}},
            "height_map": {"url": "https://x/h", "encoding": "rgb16", "offset": -9.97, "scale": 0.01}}]}}

    def test_parse_drops_urls(self):
        from roadqa.sample import parse_sample
        import json
        ctx = parse_sample(self.SAMPLE)
        self.assertEqual(ctx.tile_bounds, (-10, -10, 10, 10))
        self.assertEqual(ctx.cameras, ["cam_a"])
        self.assertNotIn("https", json.dumps(ctx.to_public()))

    def test_out_of_tile_and_far_zone(self):
        from roadqa.sample import parse_sample
        ctx = parse_sample(self.SAMPLE)
        a = A({"id": "l", "category": "lane_line", "geometry_type": "polyline", "points": [[0, 0], [50, 0]],
               "attributes": {"fill": "solid", "color": "white", "botts_dots": "no", "estimation": "no"}})
        r = run_checks([a], ctx=ctx)
        self.assertIn("CTX-001", {f["rule_id"] for f in r["findings"]})
