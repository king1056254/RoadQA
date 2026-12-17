# Development plan

## Current MVP

The web portal is PHP-rendered and uses SQLite locally or MySQL on shared hosting for accounts, assignments, immutable annotation revisions, review decisions, audit events, and saved QA reports. Admins create admin/tasker accounts and assignments; taskers can access only their assigned work. Review decisions follow Pending → Reviewed → Good / Corrections Needed / Rejected. A correction resubmission creates a new revision and returns the item to Pending. Correction and review records do not modify the source annotation.

The portal proxies to the existing private FastAPI engine for normalized JSON, uploaded label, and read-only Segments.ai sample validation. The Segments.ai key belongs in the backend process environment. For local installs use `frontend/public` as the document root and keep SQLite storage outside it. InfinityFree deployment uses the provided MySQL schema and a private config file; its PHP/MySQL test deployment does not run the FastAPI engine.

## Remaining work and known limits

- Validate the MySQL schema import and deployment on InfinityFree, including PHP 8.1+, PDO MySQL, HTTPS, and hosting permissions.
- Validate local SQLite migration and portal runtime, including cURL when uploaded-label forwarding is tested.
- Add and run PHP runtime/integration tests for setup/login, role restrictions, task assignment/submission, review transitions, report imports/exports, and upload proxying.
- Verify live Segments.ai access with authorized credentials and a confirmed dataset schema; no live account verification is claimed.
- Implement the outstanding image/LiDAR-dependent semantic inspection, 5 cm accuracy checks, full intersection and U-turn rules, road-segment partition completeness, estimation visibility checks, and visual VLC connectivity.
- Keep any unverified dataset rules as NEEDS REVIEW / NOT IMPLEMENTED; do not infer missing category mappings or claim a complete PASS.

See [FEATURE_CHECKLIST.md](./FEATURE_CHECKLIST.md) for the detailed QA implementation status and [PHP_DEPLOYMENT.md](./PHP_DEPLOYMENT.md) for hosting requirements.
