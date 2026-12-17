# Feature checklist

## IMPLEMENTED AND TESTED
- [x] Structural, geometric, relationship, temporal, and tile-context backend validators covered by unit tests
- [x] Ground/No Label Zone checks and road-segment overlap/unsplit-polyline checks
- [x] VLC conditional-type and neighbor-link checks; traffic-light/sign link-target checks
- [x] Explicit category IDs and names ingested from `task_attributes.categories`; no inferred category mapping
- [x] Unmapped IDs reported; observed geometry types recorded by actual category
- [x] Reverse-link checks configurable and off by default because the supplied manual does not establish reciprocal links
- [x] `passable` rejected on curb/road-edge links and checked against documented lane-line fills
- [x] Verdicts distinguish FAIL, WARNING, NEEDS REVIEW, and NOT IMPLEMENTED; missing modules cannot yield a complete PASS
- [x] Mocked FastAPI schema, sample, label, upload, and correction audit routes covered by automated tests
- [x] Correction API preserves original/proposed JSON, reason, actors, approval status, and audit events; no source mutation or Segments.ai write-back
- [x] Windows PowerShell setup and test instructions avoid `&&`
- [x] Python unit/API suite: 36 tests pass

## IMPLEMENTED BUT NOT VERIFIED
- [ ] PHP admin/tasker portal with SQLite and MySQL database drivers, authentication, work queues, immutable revisions, review transitions, and audit history
- [ ] InfinityFree MySQL schema export at `database/roadqa_infinityfree.sql` and private `config.php` setup
- [ ] PHP database-backed correction interface with approvals/rejections and audit-only behavior
- [ ] Admin-only JSON export of approved correction proposals, including original/proposed values and audit metadata
- [ ] PHP QA/report pages and uploaded-label forwarding
- [ ] PHP runtime lint, database import, portal integration, and InfinityFree deployment (PHP CLI and MySQL server are not available in this environment)

## PARTIALLY IMPLEMENTED
- [ ] Segments.ai integration supports schema retrieval, sample listing, label fetching, and validation, but no live account credentials/dataset test has been performed
- [ ] Temporal checks cover presence/drift and single-frame tracks; interpolation and occlusion analysis remain unavailable
- [ ] Road-segment checks cover polygon overlap and polyline boundary splitting; start/change-point rules and complete partition checks are not complete
- [ ] Intersection checks cover confirmed VLC neighbor relationships; full alignment and geometric rules remain incomplete
- [ ] Approved correction export includes proposal history only; applying changes back to source annotations is not implemented
- [ ] InfinityFree can test PHP/MySQL portal and correction workflows; QA/Segments.ai actions need a separately hosted authenticated FastAPI service, which is not yet configured

## NOT IMPLEMENTED / NOT ASSESSABLE
- [ ] Image-based semantic inspection and annotation-to-image consistency
- [ ] 5 cm accuracy verification against LiDAR/paint reference data and camera calibration
- [ ] Full intersection alignment to stop lines, crosswalks, and road edges
- [ ] U-turn lane-0 identification, 8 m gap measurement, and sign/road-layout exceptions
- [ ] Estimation endpoint visibility and complete/legal VLC-to-signal/sign connectivity checks
- [ ] Dataset-defined attribute validation where no confirmed manual rule exists
- [ ] Live Segments.ai authentication, permissions, rate-limit behavior, and production dataset schema
- [ ] Segments.ai write-back and correction application; these remain disabled

## Source-data investigations
- The supplied sample has no category schema. Category ID 1 has 25 cuboids and 15 polylines, including tracks with traffic-light-specific fields. The name remains unconfirmed; if the dataset schema identifies ID 1 as `traffic_light`, the manual's cuboid rule would classify those polylines as geometry failures.
- The sample has 22 VLC-to-curb links containing `lane_line_passable=no`. The manual says `passable` applies to lane-line links, but the JSON alone cannot prove whether the Segments.ai editor or an annotator authored the field.
- PHP tooling reports version 8.6 and zero diagnostics for the portal files. PHP CLI, a MySQL server, and an InfinityFree account are unavailable here, so database import and runtime claims are not made.
- InfinityFree's public hosting page advertises PHP and MySQL hosting. The provided MySQL schema and deployment steps are prepared for client testing, but have not been uploaded or tested on their infrastructure.
