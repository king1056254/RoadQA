# Architecture

Browser -> PHP-rendered portal (`frontend/public`) -> private FastAPI service -> pure-Python QA engine.

The PHP portal uses SQLite locally or MySQL on shared hosting for admin/tasker accounts, assignments, immutable work revisions, review decisions, correction proposals, audit events, and saved QA reports. The MySQL schema is in `database/roadqa_infinityfree.sql`. The Python service also retains its separate SQLite correction API store. The web server document root must be `frontend/public` (or the uploaded `htdocs` equivalent); protect the PHP application code and keep data stores outside public access. There is no React, Node, or frontend build step.

The backend calls Segments.ai only through the official `segments-ai` Python SDK. Dataset category IDs and names are ingested from `dataset.task_attributes.categories`; no category ID is inferred from annotation attributes. The Segments.ai SDK schema has category IDs, names, attributes, and link attributes, but does not declare annotation geometry types. RoadQA records observed geometry types and applies geometry expectations from the supplied manual only when the category name is verified. Categories absent from the manual ruleset are not assigned invented checks.

PHP correction proposals preserve original/proposed JSON, reason, optional work/report references, creator, reviewer, decision, and timestamps in the portal database. Admins can approve or reject proposals; either decision is audit-only and never mutates the source annotation or writes to Segments.ai.

The portal proxies requests server-to-server. Set `SEGMENTS_API_KEY` only in the Python service environment; do not enter it into the browser or PHP configuration. The FastAPI service currently has no authentication and must remain bound to localhost on the same host, or otherwise be protected by a trusted network boundary. See the root README and PHP deployment guide for Windows PowerShell and hosting instructions.
