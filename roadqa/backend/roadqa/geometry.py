"""Pure-Python geometry helpers (XY projection). Shapely can replace these later."""
from __future__ import annotations
import math


def _ccw(a, b, c):
    return (c[1] - a[1]) * (b[0] - a[0]) - (b[1] - a[1]) * (c[0] - a[0])


def segments_cross(p1, p2, p3, p4) -> bool:
    """True only for a proper crossing (touching endpoints do not count)."""
    d1, d2 = _ccw(p3, p4, p1), _ccw(p3, p4, p2)
    d3, d4 = _ccw(p1, p2, p3), _ccw(p1, p2, p4)
    return d1 * d2 < 0 and d3 * d4 < 0


def ring(points):
    pts = [tuple(p[:2]) for p in points]
    if len(pts) > 1 and pts[0] == pts[-1]:
        pts = pts[:-1]
    return pts


def polygon_self_intersects(points) -> bool:
    r = ring(points)
    n = len(r)
    for i in range(n):
        a, b = r[i], r[(i + 1) % n]
        for j in range(i + 1, n):
            if j == i or (j + 1) % n == i or (i + 1) % n == j:
                continue
            if segments_cross(a, b, r[j], r[(j + 1) % n]):
                return True
    return False


def polyline_self_intersects(points) -> bool:
    p = [tuple(q[:2]) for q in points]
    for i in range(len(p) - 1):
        for j in range(i + 2, len(p) - 1):
            if segments_cross(p[i], p[i + 1], p[j], p[j + 1]):
                return True
    return False


def polygon_area(points) -> float:
    r = ring(points)
    s = 0.0
    for i in range(len(r)):
        x1, y1 = r[i]
        x2, y2 = r[(i + 1) % len(r)]
        s += x1 * y2 - x2 * y1
    return abs(s) / 2


def segment_lengths(points):
    return [math.dist(points[i][:2], points[i + 1][:2]) for i in range(len(points) - 1)]


def point_on_segment(point, start, end, epsilon: float = 1e-9) -> bool:
    cross = (point[1] - start[1]) * (end[0] - start[0]) - (point[0] - start[0]) * (end[1] - start[1])
    if abs(cross) > epsilon:
        return False
    return (min(start[0], end[0]) - epsilon <= point[0] <= max(start[0], end[0]) + epsilon
            and min(start[1], end[1]) - epsilon <= point[1] <= max(start[1], end[1]) + epsilon)


def point_in_polygon(point, polygon, include_boundary: bool = True) -> bool:
    vertices = ring(polygon)
    if len(vertices) < 3:
        return False
    inside = False
    x, y = point[:2]
    for i, current in enumerate(vertices):
        following = vertices[(i + 1) % len(vertices)]
        if point_on_segment((x, y), current, following):
            return include_boundary
        if (current[1] > y) != (following[1] > y):
            cross_x = (following[0] - current[0]) * (y - current[1]) / (following[1] - current[1]) + current[0]
            if x < cross_x:
                inside = not inside
    return inside


def polygons_overlap(first, second) -> bool:
    a, b = ring(first), ring(second)
    if len(a) < 3 or len(b) < 3:
        return False
    for i in range(len(a)):
        for j in range(len(b)):
            if segments_cross(a[i], a[(i + 1) % len(a)], b[j], b[(j + 1) % len(b)]):
                return True
    if any(point_in_polygon(point, b, include_boundary=False) for point in a):
        return True
    if any(point_in_polygon(point, a, include_boundary=False) for point in b):
        return True
    for polygon, other in ((a, b), (b, a)):
        orientation = 1 if sum(
            polygon[i][0] * polygon[(i + 1) % len(polygon)][1]
            - polygon[(i + 1) % len(polygon)][0] * polygon[i][1]
            for i in range(len(polygon))
        ) > 0 else -1
        for i, start in enumerate(polygon):
            end = polygon[(i + 1) % len(polygon)]
            dx, dy = end[0] - start[0], end[1] - start[1]
            length = math.hypot(dx, dy)
            if length == 0:
                continue
            midpoint = ((start[0] + end[0]) / 2, (start[1] + end[1]) / 2)
            epsilon = max(length * 1e-8, 1e-10)
            probe = (midpoint[0] - orientation * dy / length * epsilon,
                     midpoint[1] + orientation * dx / length * epsilon)
            if point_in_polygon(probe, other, include_boundary=False):
                return True
    return False
