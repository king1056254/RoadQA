<?php
declare(strict_types=1);

const ROADQA_WORK_STATUSES = [
    'pending',
    'reviewed',
    'good',
    'corrections_needed',
    'rejected',
];

function roadqa_env(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    if ($value !== false) {
        return $value;
    }
    $config = roadqa_local_config();
    return isset($config[$name]) && is_scalar($config[$name])
        ? (string)$config[$name]
        : $default;
}

function roadqa_local_config(): array
{
    static $config = null;
    if (is_array($config)) {
        return $config;
    }
    $productionPath = __DIR__ . '/config.php';
    $localPath = __DIR__ . '/config.local.php';
    $requestHost = strtolower((string)parse_url(
        '//' . (string)($_SERVER['HTTP_HOST'] ?? ''),
        PHP_URL_HOST
    ));
    $isLocalHost = in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true)
        || str_ends_with($requestHost, '.test')
        || str_ends_with($requestHost, '.localhost');
    $path = $isLocalHost && is_file($localPath) ? $localPath : $productionPath;
    if (!is_file($path) && is_file($localPath)) {
        $path = $localPath;
    }
    if (!is_file($path)) {
        $config = [];
        return $config;
    }
    $loaded = require $path;
    if (!is_array($loaded)) {
        throw new RuntimeException('The private RoadQA config file must return an array.');
    }
    $config = $loaded;
    return $config;
}

function roadqa_config_problems(): array
{
    $problems = [];
    $driver = strtolower(trim(roadqa_env('ROADQA_DB_DRIVER', 'sqlite') ?? 'sqlite'));
    if ($driver === 'sqlite') {
        if (!extension_loaded('pdo_sqlite')) {
            $problems[] = 'Enable the PHP PDO SQLite extension (pdo_sqlite) or configure the MySQL driver.';
        }
    } elseif ($driver === 'mysql') {
        if (!extension_loaded('pdo_mysql')) {
            $problems[] = 'Enable the PHP PDO MySQL extension (pdo_mysql) on the web host.';
        }
        foreach (['ROADQA_DB_HOST', 'ROADQA_DB_NAME', 'ROADQA_DB_USER', 'ROADQA_DB_PASSWORD'] as $name) {
            if (roadqa_env($name, '') === '') {
                $problems[] = 'Set the MySQL connection values in app/config.php.';
                break;
            }
        }
    } else {
        $problems[] = 'ROADQA_DB_DRIVER must be either sqlite or mysql.';
    }
    $secret = roadqa_env('ROADQA_APP_SECRET', '');
    if (strlen($secret) < 32) {
        $problems[] = 'Set ROADQA_APP_SECRET to a random value of at least 32 characters.';
    }
    return $problems;
}

function roadqa_setup_mail_problems(): array
{
    $problems = [];
    $username = roadqa_env('ROADQA_MAIL_USERNAME', '') ?? '';
    $password = roadqa_env('ROADQA_MAIL_PASSWORD', '') ?? '';
    $host = roadqa_env('ROADQA_MAIL_HOST', '') ?? '';
    $port = filter_var(roadqa_env('ROADQA_MAIL_PORT', '587'), FILTER_VALIDATE_INT);

    if (filter_var($username, FILTER_VALIDATE_EMAIL) === false) {
        $problems[] = 'Set ROADQA_MAIL_USERNAME to the Gmail account that sends verification codes.';
    }
    if ($password === '') {
        $problems[] = "Set ROADQA_MAIL_PASSWORD to that account's Google App Password.";
    }
    if ($host === '') {
        $problems[] = 'Set ROADQA_MAIL_HOST to the SMTP server (smtp.gmail.com for Gmail).';
    }
    if ($port === false || $port < 1 || $port > 65535) {
        $problems[] = 'Set ROADQA_MAIL_PORT to a valid SMTP port (587 for Gmail STARTTLS).';
    }
    if (!is_file(__DIR__ . '/vendor/autoload.php')) {
        $problems[] = 'Install the app mail dependency by running composer install in frontend/app.';
    }
    return $problems;
}

function roadqa_setup_default_email(): string
{
    return trim(roadqa_env('ROADQA_ADMIN_EMAIL', '') ?? '');
}

function roadqa_setup_mail_ready(): bool
{
    return roadqa_setup_mail_problems() === [];
}

function roadqa_setup_code_pending(): bool
{
    $state = $_SESSION['roadqa_admin_setup_code'] ?? null;
    if (!is_array($state) || !isset($state['hash'], $state['email'], $state['expires_at'], $state['attempts'])
        || !is_string($state['hash']) || strlen($state['hash']) !== 64
        || !is_string($state['email']) || filter_var($state['email'], FILTER_VALIDATE_EMAIL) === false
        || !is_int($state['expires_at']) || $state['expires_at'] <= time()
        || !is_int($state['attempts']) || $state['attempts'] >= 5) {
        unset($_SESSION['roadqa_admin_setup_code']);
        return false;
    }
    return true;
}

function roadqa_setup_code_email(): ?string
{
    return roadqa_setup_code_pending()
        ? (string)$_SESSION['roadqa_admin_setup_code']['email']
        : null;
}

function roadqa_admin_login_uses_smtp_sender(PDO $db): bool
{
    $sender = strtolower(trim(roadqa_env('ROADQA_MAIL_USERNAME', '') ?? ''));
    if (filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }
    $query = $db->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND email = :email");
    $query->execute([':email' => $sender]);
    return (int)$query->fetchColumn() > 0;
}

function roadqa_configure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('roadqa_session');
    $secure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off'
        || roadqa_env('ROADQA_FORCE_HTTPS', '') === '1';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function roadqa_db(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }
    $driver = strtolower(trim(roadqa_env('ROADQA_DB_DRIVER', 'sqlite') ?? 'sqlite'));
    if ($driver === 'mysql') {
        if (!extension_loaded('pdo_mysql')) {
            throw new RuntimeException('The PDO MySQL extension is required.');
        }
        $host = roadqa_env('ROADQA_DB_HOST', '');
        $database = roadqa_env('ROADQA_DB_NAME', '');
        $username = roadqa_env('ROADQA_DB_USER', '');
        $password = roadqa_env('ROADQA_DB_PASSWORD', '');
        $port = filter_var(roadqa_env('ROADQA_DB_PORT', '3306'), FILTER_VALIDATE_INT);
        if ($host === '' || $database === '' || $username === '' || $password === ''
            || $port === false || $port < 1 || $port > 65535
            || preg_match('/[;\x00]/', $host . $database . $username) === 1) {
            throw new RuntimeException('MySQL connection settings are incomplete or invalid.');
        }
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $database . ';charset=utf8mb4';
        $connection = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        roadqa_migrate($connection);
        return $connection;
    }
    if ($driver !== 'sqlite') {
        throw new RuntimeException('ROADQA_DB_DRIVER must be either sqlite or mysql.');
    }
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('The PDO SQLite extension is required for the SQLite driver.');
    }
    $storageDirectory = roadqa_env(
        'ROADQA_STORAGE_DIR',
        dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data'
    );
    if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
        throw new RuntimeException('Could not create the private RoadQA storage directory.');
    }
    $databasePath = roadqa_env(
        'ROADQA_PORTAL_DB',
        $storageDirectory . DIRECTORY_SEPARATOR . 'roadqa_portal.sqlite'
    );
    $connection = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $connection->exec('PRAGMA foreign_keys = ON');
    $connection->exec('PRAGMA busy_timeout = 5000');
    $connection->exec('PRAGMA journal_mode = WAL');
    roadqa_migrate($connection);
    return $connection;
}

function roadqa_migrate(PDO $db): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        try {
            $version = (int)$db->query(
                'SELECT version FROM roadqa_schema_migrations ORDER BY version DESC LIMIT 1'
            )->fetchColumn();
        } catch (PDOException $error) {
            throw new RuntimeException(
                'The MySQL schema is missing. Import database/roadqa_infinityfree.sql using phpMyAdmin.',
                0,
                $error
            );
        }
        if ($version !== 3) {
            throw new RuntimeException('The imported RoadQA MySQL schema version is unsupported.');
        }
        return;
    }
    $version = (int)$db->query('PRAGMA user_version')->fetchColumn();
    if ($version > 3) {
        throw new RuntimeException('The RoadQA portal database is newer than this application version.');
    }
    if ($version === 3) {
        return;
    }
    if ($version === 1) {
        $db->beginTransaction();
        try {
            $db->exec("ALTER TABLE qa_reports ADD COLUMN source_type TEXT NOT NULL DEFAULT 'engine'");
            $db->exec("ALTER TABLE qa_reports ADD COLUMN source_label TEXT NOT NULL DEFAULT ''");
            $db->exec('PRAGMA user_version = 2');
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        roadqa_migrate($db);
        return;
    }
    if ($version === 2) {
        $db->beginTransaction();
        try {
            roadqa_create_sqlite_correction_schema($db);
            $db->exec('PRAGMA user_version = 3');
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        return;
    }
    $db->beginTransaction();
    try {
        $statements = [
            "CREATE TABLE users (
                id INTEGER PRIMARY KEY,
                email TEXT NOT NULL COLLATE NOCASE UNIQUE,
                display_name TEXT NOT NULL,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL CHECK (role IN ('admin', 'tasker')),
                is_active INTEGER NOT NULL DEFAULT 1 CHECK (is_active IN (0, 1)),
                must_change_password INTEGER NOT NULL DEFAULT 0 CHECK (must_change_password IN (0, 1)),
                created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
            "CREATE TABLE work_items (
                id INTEGER PRIMARY KEY,
                title TEXT NOT NULL,
                external_ref TEXT NOT NULL DEFAULT '',
                instructions TEXT NOT NULL DEFAULT '',
                tasker_id INTEGER NOT NULL REFERENCES users(id),
                created_by INTEGER NOT NULL REFERENCES users(id),
                status TEXT NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending', 'reviewed', 'good', 'corrections_needed', 'rejected')),
                annotation_json TEXT,
                revision INTEGER NOT NULL DEFAULT 0 CHECK (revision >= 0),
                submitted_at TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
            "CREATE INDEX work_items_tasker_status ON work_items(tasker_id, status, updated_at)",
            "CREATE INDEX work_items_status_updated ON work_items(status, updated_at)",
            "CREATE TABLE work_revisions (
                id INTEGER PRIMARY KEY,
                work_item_id INTEGER NOT NULL REFERENCES work_items(id) ON DELETE CASCADE,
                revision INTEGER NOT NULL,
                submitted_by INTEGER NOT NULL REFERENCES users(id),
                annotation_json TEXT NOT NULL,
                created_at TEXT NOT NULL,
                UNIQUE(work_item_id, revision)
            )",
            "CREATE TABLE work_reviews (
                id INTEGER PRIMARY KEY,
                work_item_id INTEGER NOT NULL REFERENCES work_items(id) ON DELETE CASCADE,
                reviewer_id INTEGER NOT NULL REFERENCES users(id),
                previous_status TEXT NOT NULL,
                status TEXT NOT NULL
                    CHECK (status IN ('reviewed', 'good', 'corrections_needed', 'rejected')),
                feedback TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL
            )",
            "CREATE INDEX work_reviews_item_created ON work_reviews(work_item_id, created_at)",
            "CREATE TABLE audit_events (
                id INTEGER PRIMARY KEY,
                actor_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
                actor_label TEXT NOT NULL,
                action TEXT NOT NULL,
                entity_type TEXT NOT NULL,
                entity_id INTEGER,
                details_json TEXT NOT NULL DEFAULT '{}',
                created_at TEXT NOT NULL
            )",
            "CREATE INDEX audit_events_entity ON audit_events(entity_type, entity_id, created_at)",
            "CREATE TABLE login_attempts (
                attempt_key TEXT PRIMARY KEY,
                failures INTEGER NOT NULL,
                window_started_at INTEGER NOT NULL,
                locked_until INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE TABLE qa_reports (
                id INTEGER PRIMARY KEY,
                work_item_id INTEGER REFERENCES work_items(id) ON DELETE SET NULL,
                created_by INTEGER NOT NULL REFERENCES users(id),
                source_type TEXT NOT NULL DEFAULT 'engine',
                source_label TEXT NOT NULL DEFAULT '',
                verdict TEXT NOT NULL,
                report_json TEXT NOT NULL,
                created_at TEXT NOT NULL
            )",
            "CREATE INDEX qa_reports_created ON qa_reports(created_at)",
        ];
        foreach ($statements as $statement) {
            $db->exec($statement);
        }
        roadqa_create_sqlite_correction_schema($db);
        $db->exec('PRAGMA user_version = 3');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function roadqa_create_sqlite_correction_schema(PDO $db): void
{
    $db->exec(
        "CREATE TABLE correction_proposals (
            id INTEGER PRIMARY KEY,
            work_item_id INTEGER REFERENCES work_items(id) ON DELETE SET NULL,
            qa_report_id INTEGER REFERENCES qa_reports(id) ON DELETE SET NULL,
            original_json TEXT NOT NULL,
            proposed_json TEXT NOT NULL,
            reason TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending'
                CHECK (status IN ('pending', 'approved', 'rejected')),
            created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
            created_by_label TEXT NOT NULL,
            reviewed_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
            reviewed_by_label TEXT,
            decision_feedback TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            reviewed_at TEXT
        )"
    );
    $db->exec('CREATE INDEX correction_proposals_status_created ON correction_proposals(status, created_at)');
    $db->exec('CREATE INDEX correction_proposals_work_item ON correction_proposals(work_item_id)');
    $db->exec('CREATE INDEX correction_proposals_qa_report ON correction_proposals(qa_report_id)');
}

function roadqa_begin_write_transaction(PDO $db): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $db->beginTransaction();
        $db->exec('UPDATE login_attempts SET failures = failures WHERE 0');
        return;
    }
    $db->beginTransaction();
}

function roadqa_for_update_clause(PDO $db): string
{
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function roadqa_lock_initial_admin_setup(PDO $db): void
{
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $db->query('SELECT version FROM roadqa_schema_migrations WHERE version = 3 FOR UPDATE')->fetchColumn();
    }
}

function roadqa_now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function roadqa_h(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function roadqa_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function roadqa_verify_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    $expected = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submitted) || !is_string($expected) || $expected === ''
        || !hash_equals($expected, $submitted)) {
        http_response_code(403);
        throw new RuntimeException('Your form session expired. Reload the page and submit again.');
    }
}

function roadqa_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function roadqa_take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function roadqa_redirect(string $page, array $parameters = []): never
{
    $query = http_build_query(['page' => $page] + $parameters);
    header('Location: index.php?' . $query, true, 303);
    exit;
}

function roadqa_audit(
    PDO $db,
    ?int $actorId,
    string $actorLabel,
    string $action,
    string $entityType,
    ?int $entityId,
    array $details = []
): void {
    $statement = $db->prepare(
        'INSERT INTO audit_events(actor_id, actor_label, action, entity_type, entity_id, details_json, created_at)
         VALUES(:actor_id, :actor_label, :action, :entity_type, :entity_id, :details_json, :created_at)'
    );
    $statement->execute([
        ':actor_id' => $actorId,
        ':actor_label' => $actorLabel,
        ':action' => $action,
        ':entity_type' => $entityType,
        ':entity_id' => $entityId,
        ':details_json' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ':created_at' => roadqa_now(),
    ]);
}

function roadqa_current_user(PDO $db): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    if (!is_int($id) && !ctype_digit((string)$id)) {
        return null;
    }
    $statement = $db->prepare(
        'SELECT id, email, display_name, role, is_active, must_change_password
         FROM users WHERE id = :id LIMIT 1'
    );
    $statement->execute([':id' => (int)$id]);
    $user = $statement->fetch();
    if (!$user || (int)$user['is_active'] !== 1) {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }
    $user['id'] = (int)$user['id'];
    $user['must_change_password'] = (bool)$user['must_change_password'];
    return $user;
}

function roadqa_require_user(?array $user): void
{
    if ($user === null) {
        roadqa_redirect('login');
    }
}

function roadqa_require_admin(?array $user): void
{
    roadqa_require_user($user);
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        throw new RuntimeException('Administrator access is required for this page.');
    }
}

function roadqa_has_admin(PDO $db): bool
{
    return (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0;
}

function roadqa_password_errors(string $password): array
{
    $errors = [];
    if (strlen($password) < 6) {
        $errors[] = 'Use a password with at least 6 characters.';
    }
    if (strlen($password) > 1024) {
        $errors[] = 'Password is too long.';
    }
    return $errors;
}

function roadqa_login_key(string $email): string
{
    $secret = roadqa_env('ROADQA_APP_SECRET', '');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return hash_hmac('sha256', strtolower($email) . "\0" . $ip, $secret);
}

roadqa_configure_session();
