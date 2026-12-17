# PHP portal deployment

## Requirements

- PHP 8.1 or later.
- PDO driver: `pdo_sqlite` for the local default, or `pdo_mysql` for InfinityFree.
- The `curl` extension is needed for uploaded-label forwarding; portal login, assignments, reviews, and reports do not require it.
- A web server configured to execute PHP with `frontend/public` (or its contents in InfinityFree `htdocs`) as the document root. Do not expose the repository root or application source.
- HTTPS for all public access.
- The Python FastAPI QA engine, bound to localhost on the same host when possible. Keep its port private.

The `.htaccess` file adds basic response headers when using Apache with `mod_headers`. Nginx and other servers need equivalent configuration at the server level.

## Configuration

Set these as server-side environment variables using the web host's protected configuration mechanism. On InfinityFree, copy `frontend/app/config.example.php` to the private `frontend/app/config.php`; do not commit credentials or place them in browser-visible JavaScript. The app also supports the older `config.local.php` name when `config.php` is absent:

| Variable | Requirement |
| --- | --- |
| `ROADQA_APP_SECRET` | Random secret of at least 32 characters, used for login-attempt HMACs. |
| `ROADQA_ADMIN_SETUP_TOKEN` | Random secret of at least 24 characters for creating the first admin. Remove it after initial setup. |
| `ROADQA_STORAGE_DIR` | Optional absolute path for private SQLite storage. Default is the project-root `data` directory. Used only with the SQLite driver. |
| `ROADQA_PORTAL_DB` | Optional absolute path to the portal SQLite file; overrides the default file under `ROADQA_STORAGE_DIR`. Used only with the SQLite driver. |
| `ROADQA_DB_DRIVER` | `sqlite` (default) or `mysql`. |
| `ROADQA_DB_HOST`, `ROADQA_DB_NAME`, `ROADQA_DB_USER`, `ROADQA_DB_PASSWORD` | Required for the MySQL driver; use the exact values from the hosting control panel. |
| `ROADQA_DB_PORT` | MySQL port; defaults to `3306`. |
| `ROADQA_ENGINE_URL` | Optional private FastAPI URL. Defaults to `http://127.0.0.1:8000`. |
| `ROADQA_FORCE_HTTPS` | Set to `1` only when the site is HTTPS, including when TLS terminates at a trusted reverse proxy. |

Set `SEGMENTS_API_KEY` in the **Python backend service environment**, not in PHP or the browser. The portal's QA validation page identifies where dataset and sample UUIDs are entered.

For local development on Windows PowerShell, generate secrets and launch the portal as shown in the root [README](../README.md). The PHP built-in web server is not suitable for public production hosting.

## InfinityFree setup

1. In the InfinityFree control panel, create a MySQL database. Record the database hostname, database name, username, and password shown there.
2. Open that database in phpMyAdmin, select it, and import `database/roadqa_infinityfree.sql`. The SQL file creates schema version 3, including the portal correction-audit tables; it does not create an admin or contain credentials.
3. Upload the **contents** of `frontend/public` directly into `htdocs` (including `index.php`, `.htaccess`, and `assets`); do not upload the `frontend` parent folder as a nested folder.
4. Upload the `frontend/app` directory as `htdocs/app`. Keep its `.htaccess`, which denies direct web access while allowing PHP includes. If your FTP account permits files beside `htdocs`, keeping `app` there is preferable; the front controller checks both locations.
5. Copy `frontend/app/config.example.php` to `app/config.php` and fill in the MySQL connection values. Set `ROADQA_DB_DRIVER` to `mysql`, create a unique `ROADQA_APP_SECRET` (at least 32 characters), and set a private `ROADQA_ADMIN_SETUP_TOKEN` (at least 24 characters). Generate secrets locally with `python -c "import secrets; print(secrets.token_hex(32))"` and `python -c "import secrets; print(secrets.token_urlsafe(32))"`.
6. Visit `https://your-site.example/?page=setup` to create the first admin. Remove the setup-token entry from `config.php` after setup. Confirm direct requests to `/app/config.php` are forbidden if `app` is under `htdocs`.

The `config.php` file is outside the public directory where possible, ignored by Git, and must not be sent to the client. The host's own MySQL database backup and retention policies apply; the SQLite backup instructions below are for local deployments.

## PHP and web-server limits

Label and sample uploads are limited to 160 MB each. Configure PHP and any reverse proxy to accept the combined multipart request. For example, set `upload_max_filesize` to at least `160M`, `post_max_size` above `320M`, and request/runtime timeouts above 600 seconds. Apply equivalent body-size and timeout limits in the web server or proxy. Do not raise limits beyond what the host can safely process.

## First administrator and user accounts

1. Deploy the application and import the database schema when using MySQL.
2. Set the required environment variables or private config-file entries. For SQLite, ensure the storage directory is writable by the PHP worker.
3. Visit `/index.php?page=setup` over HTTPS and create the first administrator with the setup token.
4. Remove `ROADQA_ADMIN_SETUP_TOKEN` from the environment or `config.php` after setup.
5. The administrator signs in and provisions team accounts. Temporary passwords are displayed once; deliver them to teammates through a secure channel. Users must change them at first sign-in.

Admin registration is not publicly open. Protect admin accounts with strong unique passwords and restrict access to the portal.

## Private QA engine and Segments.ai

Run FastAPI on `127.0.0.1:8000` on the same host as PHP. The FastAPI routes currently have no service authentication. Do not expose them to the public internet or an untrusted network. InfinityFree shared hosting does not provide the local FastAPI process used in development; client tests there can cover portal and MySQL workflows, while QA/Segments.ai actions remain unavailable until a separately hosted, authenticated engine integration is implemented. Setting `ROADQA_ENGINE_URL` alone does not secure the connection.

The PHP portal calls FastAPI server-to-server. Browser clients never receive the Segments.ai key. Set the key in the backend service environment and use the portal's **QA validation → Segments.ai** page to enter a dataset identifier, load its schema or sample list, then validate by sample UUID.

## Storage, updates, and verification

For local SQLite deployments, keep the database directory outside the web root and back it up before upgrades; the app runs SQLite migrations on startup. Include the `-wal`/`-shm` files only when taking a file-level backup of a live database; prefer a consistent SQLite backup procedure. For MySQL deployments, export the database from phpMyAdmin before schema changes.

Before deployment, run the Python backend tests and lint all PHP files with the host's PHP CLI:

```powershell
Set-Location 'C:\path\to\roadqa'
Get-ChildItem .\frontend -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

Then test initial admin setup, login/logout, tasker access restrictions, assignment creation, work revision submission, review transitions, QA report import/export, approved-correction JSON export, uploaded-label validation, and Segments.ai calls with authorized credentials. The approved-correction export is administrator-only and records its use in the audit log; exported proposals do not modify source annotations. The current development environment has no PHP CLI, so the PHP runtime and live-host flows have not been verified here.
