# RoadQA AI

RoadQA is a PHP-rendered admin/tasker portal backed by SQLite locally or MySQL on shared hosting, with the existing FastAPI/Python QA engine. It has no React, Node, or frontend build step. Taskers submit annotation revisions, admins review outcomes, and the portal retains review and audit history. Original annotations are never silently modified.

## Windows PowerShell setup

Install the Python dependencies from the repository root:

```powershell
Set-Location 'C:\path\to\roadqa'
python -m pip install -r .\backend\requirements.txt
```

In one PowerShell terminal, start the private QA backend. Set a random `ROADQA_ENGINE_TOKEN` (at least 32 URL-safe characters) and the Segments.ai API key here. The token must also be set in the PHP terminal; neither secret belongs in the browser:

```powershell
Set-Location 'C:\path\to\roadqa\backend'
$env:SEGMENTS_API_KEY = 'your-Segments.ai-key'
$env:ROADQA_ENGINE_TOKEN = 'paste-the-same-random-token-in-both-terminals'
python -m uvicorn roadqa.api:app --host 127.0.0.1 --port 8000
```

In another terminal, configure and start the PHP portal (PHP 8.1+ and `pdo_sqlite` are required for the local default; `curl` is only needed for label-file uploads):

```powershell
Set-Location 'C:\path\to\roadqa'
$env:ROADQA_APP_SECRET = (python -c "import secrets; print(secrets.token_hex(32))")
$env:ROADQA_ENGINE_TOKEN = 'paste-the-same-random-token-in-both-terminals'
$env:ROADQA_STORAGE_DIR = (Join-Path $PWD 'data')
Set-Location .\frontend\public
php -S 127.0.0.1:8080
```

First install the app mail dependency from `frontend\app` with `composer install`, then configure `ROADQA_MAIL_USERNAME` and Gmail `ROADQA_MAIL_PASSWORD` (a Google App Password) in private server config. On the setup page, enter the admin's own email; the code is sent there from the configured Gmail sender. Open `http://127.0.0.1:8080/?page=setup` to request the one-time code and create the first administrator. The code is valid for 10 minutes and limited to five attempts. This built-in PHP server is for local development only; see [PHP deployment](./docs/PHP_DEPLOYMENT.md) before publishing.

### Laragon

For Laragon's default project-root virtual host, create a private SQLite config once:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\scripts\configure-laragon.ps1
```

Then open `http://localhost/roadqa/` (tested). If Laragon's automatic virtual hosts are enabled for this project, `http://roadqa.test/` also works. The root `index.php` forwards to `frontend/public/index.php`; root `.htaccess` maps `/assets/` to the public assets and blocks access to source, SQL, and database files. Local `.test`/localhost requests use the ignored `frontend/app/config.local.php`; it uses SQLite storage outside `www` and does not overwrite your MySQL `config.php`. Configure the Gmail SMTP app password in that private local config before requesting the first-admin code. Enter the admin's own email on the setup page; the configured Gmail account sends the code.

The Segments.ai workflow is under **QA validation** → **Segments.ai**. Enter the dataset identifier (for example, `owner/dataset`), load the schema or samples, then fetch a sample by UUID. The API key remains in the backend process environment.

The supplied [legacy QA report](./real_sample_report.json) can be imported from QA validation. It is labelled historical and is not recalculated; run the exported label through the backend for a current report.

## InfinityFree client-test deployment

The portal supports InfinityFree's MySQL database mode. From the repository root, create a correctly laid-out upload folder:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\scripts\package-infinityfree.ps1
```

Run `composer install` in `frontend\app` first so PHPMailer is included in the package. The script creates `dist/infinityfree-upload` with `index.php` at its root, `assets` beside it, and the protected PHP files under `app`. It excludes the backend source, SQL dump, and any local private config. The root `.htaccess` also blocks any old `backend`/`database` folders and sensitive data-file extensions that remain in `htdocs`. Import [database/roadqa_infinityfree.sql](./database/roadqa_infinityfree.sql) from your own computer using phpMyAdmin; do not upload the SQL dump to `htdocs`. Edit `dist/infinityfree-upload/app/config.php` with that database's values, the HTTPS URL of your hosted Python service, a fresh `ROADQA_ENGINE_TOKEN` shared with that service, and a Gmail SMTP username and App Password. On first setup, the admin enters the address they will use to sign in, and the code is sent there from the configured Gmail account. Then upload the **contents** of `dist/infinityfree-upload` directly into `htdocs`. Do not upload the repository root or the `dist` folder itself. Keep both `.htaccess` files in place.

The site root will open the portal automatically after configuration and database import. It will continue to show the setup-required page until valid MySQL credentials and a random application secret are configured; that security check must not be bypassed. Detailed steps, including the first administrator setup, are in [docs/PHP_DEPLOYMENT.md](./docs/PHP_DEPLOYMENT.md).

InfinityFree can host the PHP/MySQL portal, but it does not provide a persistent Python ASGI process for the FastAPI engine. Deploy `backend/Dockerfile` to a separate managed container/ASGI host with an always-on service and persistent storage mounted at `/data`. Configure `ROADQA_ENGINE_TOKEN` on that service and use the exact same value in the PHP `app/config.php`; set `ROADQA_ENGINE_URL` there to the HTTPS service URL. Put `SEGMENTS_API_KEY` only in the Python service environment. Every processing/API endpoint requires the shared bearer token; only `/api/health` is public. Without this separate service, portal accounts and work/review workflows still work, but QA and Segments.ai processing will not.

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
php .\tests\php\admin_setup_code.php
```

Offline label validation can use an exported Segments.ai dataset JSON as schema:

```powershell
Set-Location 'C:\path\to\roadqa\backend'
python -m roadqa.cli .\label.json --schema .\dataset.json --sample .\sample.json --out .\report.json
```

Without a dataset schema, category IDs remain unmapped and the report requires review. A clean PASS is never returned while required inspection modules are not implemented.

See [docs/FEATURE_CHECKLIST.md](./docs/FEATURE_CHECKLIST.md), [docs/SEGMENTS_INTEGRATION.md](./docs/SEGMENTS_INTEGRATION.md), and [docs/PHP_DEPLOYMENT.md](./docs/PHP_DEPLOYMENT.md) for status and deployment details.
