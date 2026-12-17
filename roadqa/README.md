# RoadQA AI

RoadQA is a PHP-rendered admin/tasker portal backed by SQLite locally or MySQL on shared hosting, with the existing FastAPI/Python QA engine. It has no React, Node, or frontend build step. Taskers submit annotation revisions, admins review outcomes, and the portal retains review and audit history. Original annotations are never silently modified.

## Windows PowerShell setup

Install the Python dependencies from the repository root:

```powershell
Set-Location 'C:\path\to\roadqa'
python -m pip install -r .\backend\requirements.txt
```

In one PowerShell terminal, start the private QA backend. Enter the Segments.ai API key here, not in the PHP page or browser:

```powershell
Set-Location 'C:\path\to\roadqa\backend'
$env:SEGMENTS_API_KEY = 'your-Segments.ai-key'
python -m uvicorn roadqa.api:app --host 127.0.0.1 --port 8000
```

In another terminal, configure and start the PHP portal (PHP 8.1+ and `pdo_sqlite` are required for the local default; `curl` is only needed for label-file uploads):

```powershell
Set-Location 'C:\path\to\roadqa'
$env:ROADQA_APP_SECRET = (python -c "import secrets; print(secrets.token_hex(32))")
$env:ROADQA_ADMIN_SETUP_TOKEN = (python -c "import secrets; print(secrets.token_urlsafe(32))")
$env:ROADQA_STORAGE_DIR = (Join-Path $PWD 'data')
Set-Location .\frontend\public
php -S 127.0.0.1:8080
```

Open `http://127.0.0.1:8080/?page=setup` to create the first administrator. Keep the setup token private and remove it from the server environment after the account is created. This built-in PHP server is for local development only; see [PHP deployment](./docs/PHP_DEPLOYMENT.md) before publishing.

The Segments.ai workflow is under **QA validation** → **Segments.ai**. Enter the dataset identifier (for example, `owner/dataset`), load the schema or samples, then fetch a sample by UUID. The API key remains in the backend process environment.

The supplied [legacy QA report](./real_sample_report.json) can be imported from QA validation. It is labelled historical and is not recalculated; run the exported label through the backend for a current report.

## InfinityFree client-test deployment

The portal supports InfinityFree's MySQL database mode. Import [database/roadqa_infinityfree.sql](./database/roadqa_infinityfree.sql) into the database created in the hosting control panel, upload the contents of `frontend/public` to `htdocs`, then upload `frontend/app` as `htdocs/app` (or as an `app` directory beside `htdocs`). The app directory includes an access-deny `.htaccess`; keep it in place.

Copy `frontend/app/config.example.php` to `frontend/app/config.php` on the host and enter the database host, name, username, password, and fresh application/setup secrets from the hosting panel. The private config is ignored by Git and must never be shared publicly. Detailed steps, including the first administrator setup, are in [docs/PHP_DEPLOYMENT.md](./docs/PHP_DEPLOYMENT.md).

InfinityFree can host the PHP/MySQL portal, but the RoadQA QA functions also need the separate FastAPI service. The current FastAPI API has no service authentication, so do not expose it publicly; until a secured reachable engine is configured, use InfinityFree to test portal accounts, assignments, submissions, reviews, and the database-backed correction audit. QA/Segments.ai actions will report the backend as unavailable.

## Validation and tests

Run the backend unit and API tests:

```powershell
Set-Location 'C:\path\to\roadqa\backend'
python -m unittest discover -s tests -v
```

Lint PHP files when the PHP CLI is installed:

```powershell
Set-Location 'C:\path\to\roadqa'
Get-ChildItem .\frontend -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

Offline label validation can use an exported Segments.ai dataset JSON as schema:

```powershell
Set-Location 'C:\path\to\roadqa\backend'
python -m roadqa.cli .\label.json --schema .\dataset.json --sample .\sample.json --out .\report.json
```

Without a dataset schema, category IDs remain unmapped and the report requires review. A clean PASS is never returned while required inspection modules are not implemented.

See [docs/FEATURE_CHECKLIST.md](./docs/FEATURE_CHECKLIST.md), [docs/SEGMENTS_INTEGRATION.md](./docs/SEGMENTS_INTEGRATION.md), and [docs/PHP_DEPLOYMENT.md](./docs/PHP_DEPLOYMENT.md) for status and deployment details.
