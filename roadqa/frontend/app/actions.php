<?php
declare(strict_types=1);

require_once __DIR__ . '/engine.php';

function roadqa_post(PDO $db, ?array $user): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        throw new RuntimeException('This action requires a POST request.');
    }
    roadqa_verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    switch ($action) {
        case 'login':
            roadqa_login($db);
            return;
        case 'setup_admin':
            roadqa_setup_admin($db);
            return;
        case 'send_admin_setup_code':
            roadqa_send_admin_setup_code($db);
            return;
        case 'logout':
            roadqa_require_user($user);
            roadqa_logout($db, $user);
            return;
        case 'change_password':
            roadqa_require_user($user);
            roadqa_change_password($db, $user);
            return;
        case 'create_team_member':
            roadqa_require_admin($user);
            roadqa_create_team_member($db, $user);
            return;
        case 'create_work_item':
            roadqa_require_admin($user);
            roadqa_create_work_item($db, $user);
            return;
        case 'submit_work':
            roadqa_require_user($user);
            roadqa_submit_work($db, $user);
            return;
        case 'review_work':
            roadqa_require_admin($user);
            roadqa_review_work($db, $user);
            return;
        case 'run_qa':
            roadqa_require_admin($user);
            roadqa_run_work_qa($db, $user);
            return;
        case 'run_manual_qa':
            roadqa_require_admin($user);
            roadqa_run_manual_qa($db, $user);
            return;
        case 'load_segments_schema':
            roadqa_require_admin($user);
            roadqa_load_segments_schema();
            return;
        case 'load_segments_samples':
            roadqa_require_admin($user);
            roadqa_load_segments_samples();
            return;
        case 'validate_segments_sample':
            roadqa_require_admin($user);
            roadqa_validate_segments_sample($db, $user);
            return;
        case 'upload_label':
            roadqa_require_admin($user);
            roadqa_upload_label($db, $user);
            return;
        case 'import_report':
            roadqa_require_admin($user);
            roadqa_import_report($db, $user);
            return;
        case 'propose_correction':
            roadqa_require_admin($user);
            roadqa_propose_correction($db, $user);
            return;
        case 'approve_correction':
            roadqa_require_admin($user);
            roadqa_approve_correction($db, $user);
            return;
        case 'reject_correction':
            roadqa_require_admin($user);
            roadqa_reject_correction($db, $user);
            return;
        default:
            http_response_code(400);
            throw new RuntimeException('Unknown form action.');
    }
}

function roadqa_login(PDO $db): void
{
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $email === '' || strlen($email) > 254) {
        roadqa_flash('error', 'Enter a valid email address and password.');
        roadqa_redirect('login');
    }
    $key = roadqa_login_key($email);
    $now = time();
    $attempt = $db->prepare('SELECT failures, window_started_at, locked_until FROM login_attempts WHERE attempt_key = :key');
    $attempt->execute([':key' => $key]);
    $state = $attempt->fetch() ?: null;
    if ($state && (int)$state['locked_until'] > $now) {
        roadqa_flash('error', 'Too many unsuccessful sign-in attempts. Try again in 15 minutes.');
        roadqa_redirect('login');
    }

    $query = $db->prepare(
        'SELECT id, email, display_name, password_hash, role, is_active, must_change_password
         FROM users WHERE email = :email LIMIT 1'
    );
    $query->execute([':email' => $email]);
    $candidate = $query->fetch();
    static $dummyHash = null;
    if (!is_string($dummyHash)) {
        $dummyHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }
    $passwordHash = is_array($candidate) ? $candidate['password_hash'] : $dummyHash;
    $validPassword = password_verify($password, $passwordHash);
    if (!$candidate || (int)$candidate['is_active'] !== 1 || !$validPassword) {
        roadqa_record_failed_login($db, $key, $state, $now);
        roadqa_flash('error', 'Email or password is incorrect.');
        roadqa_redirect('login');
    }

    $db->prepare('DELETE FROM login_attempts WHERE attempt_key = :key')->execute([':key' => $key]);
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$candidate['id'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    roadqa_audit(
        $db,
        (int)$candidate['id'],
        (string)$candidate['display_name'],
        'login',
        'user',
        (int)$candidate['id']
    );
    roadqa_redirect(!empty($candidate['must_change_password']) ? 'change-password' : 'dashboard');
}

function roadqa_record_failed_login(PDO $db, string $key, ?array $state, int $now): void
{
    $windowSeconds = 900;
    if (!$state || $now - (int)$state['window_started_at'] >= $windowSeconds) {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $db->prepare(
                'INSERT INTO login_attempts(attempt_key, failures, window_started_at, locked_until)
                 VALUES(:key, 1, :started, 0)
                 ON DUPLICATE KEY UPDATE failures = 1, window_started_at = :started_update, locked_until = 0'
            )->execute([':key' => $key, ':started' => $now, ':started_update' => $now]);
        } else {
            $db->prepare(
                'INSERT INTO login_attempts(attempt_key, failures, window_started_at, locked_until)
                 VALUES(:key, 1, :started, 0)
                 ON CONFLICT(attempt_key) DO UPDATE SET failures = 1, window_started_at = excluded.window_started_at, locked_until = 0'
            )->execute([':key' => $key, ':started' => $now]);
        }
        return;
    }
    $failures = (int)$state['failures'] + 1;
    $lockedUntil = $failures >= 5 ? $now + $windowSeconds : 0;
    $db->prepare(
        'UPDATE login_attempts SET failures = :failures, locked_until = :locked_until WHERE attempt_key = :key'
    )->execute([':failures' => $failures, ':locked_until' => $lockedUntil, ':key' => $key]);
}

function roadqa_send_admin_setup_code(PDO $db): void
{
    if (roadqa_has_admin($db)) {
        roadqa_redirect('login');
    }
    if (!roadqa_setup_mail_ready()) {
        roadqa_flash('error', 'Email setup is incomplete. Check the private server mail settings.');
        roadqa_redirect('setup');
    }
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        roadqa_flash('error', 'Enter a valid administrator email address.');
        roadqa_redirect('setup');
    }
    if (!roadqa_allow_admin_setup_email($db, $email, time())) {
        roadqa_flash('error', 'Please wait before requesting another code, or try again later.');
        roadqa_redirect('setup');
    }
    $code = str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    try {
        roadqa_send_admin_setup_email($email, $code);
    } catch (Throwable $error) {
        error_log('RoadQA setup email delivery failed: ' . get_class($error) . ': ' . $error->getMessage());
        roadqa_flash('error', 'The verification email could not be sent. Check the private SMTP settings.');
        roadqa_redirect('setup');
    }
    $_SESSION['roadqa_admin_setup_code'] = [
        'hash' => hash_hmac('sha256', $code, roadqa_env('ROADQA_APP_SECRET', '') ?? ''),
        'email' => $email,
        'expires_at' => time() + 600,
        'attempts' => 0,
    ];
    roadqa_flash('success', 'A verification code was sent to the email address you entered.');
    roadqa_redirect('setup');
}

function roadqa_allow_admin_setup_email(PDO $db, string $email, int $now): bool
{
    $secret = roadqa_env('ROADQA_APP_SECRET', '') ?? '';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $key = hash_hmac('sha256', "admin-setup-email\0" . strtolower($email) . "\0" . $ip, $secret);
    $isMysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';

    roadqa_begin_write_transaction($db);
    try {
        $insert = $isMysql
            ? 'INSERT IGNORE INTO login_attempts(attempt_key, failures, window_started_at, locked_until)
               VALUES(:key, 0, :now, 0)'
            : 'INSERT OR IGNORE INTO login_attempts(attempt_key, failures, window_started_at, locked_until)
               VALUES(:key, 0, :now, 0)';
        $db->prepare($insert)->execute([':key' => $key, ':now' => $now]);
        $query = $db->prepare(
            'SELECT failures, window_started_at, locked_until FROM login_attempts WHERE attempt_key = :key'
            . roadqa_for_update_clause($db)
        );
        $query->execute([':key' => $key]);
        $state = $query->fetch();
        if (!$state) {
            throw new RuntimeException('Could not read the administrator setup email rate limit.');
        }

        $windowStarted = (int)$state['window_started_at'];
        $failures = (int)$state['failures'];
        if ($now - $windowStarted >= 3600) {
            $db->prepare(
                'UPDATE login_attempts SET failures = 1, window_started_at = :now, locked_until = :next_send
                 WHERE attempt_key = :key'
            )->execute([':now' => $now, ':next_send' => $now + 60, ':key' => $key]);
            $db->commit();
            return true;
        }
        if ((int)$state['locked_until'] > $now) {
            $db->rollBack();
            return false;
        }
        if ($failures >= 5) {
            $db->prepare('UPDATE login_attempts SET locked_until = :until WHERE attempt_key = :key')
                ->execute([':until' => $windowStarted + 3600, ':key' => $key]);
            $db->commit();
            return false;
        }
        $db->prepare(
            'UPDATE login_attempts SET failures = failures + 1, locked_until = :next_send
             WHERE attempt_key = :key'
        )->execute([':next_send' => $now + 60, ':key' => $key]);
        $db->commit();
        return true;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function roadqa_send_admin_setup_email(string $email, string $code): void
{
    require_once __DIR__ . '/vendor/autoload.php';
    $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    $username = trim(roadqa_env('ROADQA_MAIL_USERNAME', '') ?? '');
    $password = preg_replace('/\s+/', '', roadqa_env('ROADQA_MAIL_PASSWORD', '') ?? '');
    $mailer->isSMTP();
    $mailer->Host = roadqa_env('ROADQA_MAIL_HOST', 'smtp.gmail.com') ?? 'smtp.gmail.com';
    $mailer->SMTPAuth = true;
    $mailer->Username = $username;
    $mailer->Password = $password;
    $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Port = (int)(roadqa_env('ROADQA_MAIL_PORT', '587') ?? '587');
    $mailer->Timeout = 15;
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom($username, 'RoadQA AI');
    $mailer->addAddress($email);
    $mailer->Subject = 'Your RoadQA administrator verification code';
    $mailer->Body = "Your RoadQA administrator setup code is: {$code}\n\n"
        . "It expires in 10 minutes and can be used once. If you did not request it, ignore this email.";
    if (!$mailer->send()) {
        throw new RuntimeException('The setup verification email was not accepted by the SMTP server.');
    }
}

function roadqa_verify_admin_setup_code(string $submittedCode): bool
{
    if (!roadqa_setup_code_pending()) {
        return false;
    }
    $state = $_SESSION['roadqa_admin_setup_code'];
    $expectedHash = hash_hmac(
        'sha256',
        $submittedCode,
        roadqa_env('ROADQA_APP_SECRET', '') ?? ''
    );
    if (preg_match('/\A[0-9]{8}\z/', $submittedCode) !== 1
        || !hash_equals($state['hash'], $expectedHash)) {
        $state['attempts']++;
        if ($state['attempts'] >= 5) {
            unset($_SESSION['roadqa_admin_setup_code']);
        } else {
            $_SESSION['roadqa_admin_setup_code'] = $state;
        }
        return false;
    }
    unset($_SESSION['roadqa_admin_setup_code']);
    return true;
}

function roadqa_setup_admin(PDO $db): void
{
    $setupEmail = roadqa_setup_code_email();
    if ($setupEmail === null) {
        roadqa_flash('error', 'Request a fresh verification code before creating the administrator.');
        roadqa_redirect('setup');
    }
    $email = strtolower($setupEmail);
    $name = trim((string)($_POST['display_name'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirmation = (string)($_POST['password_confirmation'] ?? '');
    if ($name === '' || strlen($name) > 100) {
        roadqa_flash('error', 'Enter a name between 1 and 100 characters.');
        roadqa_redirect('setup');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        roadqa_flash('error', 'Enter a valid email address.');
        roadqa_redirect('setup');
    }
    $passwordErrors = roadqa_password_errors($password);
    if ($passwordErrors || $password !== $confirmation) {
        roadqa_flash('error', $passwordErrors[0] ?? 'Password confirmation does not match.');
        roadqa_redirect('setup');
    }
    if (!roadqa_verify_admin_setup_code(trim((string)($_POST['setup_code'] ?? '')))) {
        roadqa_flash('error', 'The verification code is invalid, expired, or has used all attempts.');
        roadqa_redirect('setup');
    }

    roadqa_begin_write_transaction($db);
    try {
        roadqa_lock_initial_admin_setup($db);
        if (roadqa_has_admin($db)) {
            $db->rollBack();
            roadqa_flash('error', 'Administrator setup is already complete.');
            roadqa_redirect('login');
        }
        $statement = $db->prepare(
            "INSERT INTO users(email, display_name, password_hash, role, is_active, must_change_password, created_at, updated_at)
             VALUES(:email, :display_name, :password_hash, 'admin', 1, 0, :created_at, :updated_at)"
        );
        $now = roadqa_now();
        $statement->execute([
            ':email' => $email,
            ':display_name' => $name,
            ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $id = (int)$db->lastInsertId();
        roadqa_audit($db, $id, $name, 'initial_admin_created', 'user', $id);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($error instanceof PDOException && str_contains(strtolower($error->getMessage()), 'unique')) {
            roadqa_flash('error', 'An account already uses that email address.');
            roadqa_redirect('setup');
        }
        throw $error;
    }
    roadqa_flash('success', 'Administrator account created. Sign in to continue.');
    roadqa_redirect('login');
}

function roadqa_logout(PDO $db, array $user): void
{
    roadqa_audit($db, $user['id'], $user['display_name'], 'logout', 'user', $user['id']);
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $parameters = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $parameters['path'] ?: '/',
            'secure' => (bool)$parameters['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
    header('Location: index.php?page=login', true, 303);
    exit;
}

function roadqa_change_password(PDO $db, array $user): void
{
    $current = (string)($_POST['current_password'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $confirmation = (string)($_POST['password_confirmation'] ?? '');
    $query = $db->prepare('SELECT password_hash FROM users WHERE id = :id');
    $query->execute([':id' => $user['id']]);
    $hash = $query->fetchColumn();
    if (!is_string($hash) || !password_verify($current, $hash)) {
        roadqa_flash('error', 'Current password is incorrect.');
        roadqa_redirect('change-password');
    }
    $errors = roadqa_password_errors($password);
    if ($errors || $password !== $confirmation) {
        roadqa_flash('error', $errors[0] ?? 'Password confirmation does not match.');
        roadqa_redirect('change-password');
    }
    $db->prepare(
        'UPDATE users SET password_hash = :password_hash, must_change_password = 0, updated_at = :updated_at
         WHERE id = :id'
    )->execute([
        ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ':updated_at' => roadqa_now(),
        ':id' => $user['id'],
    ]);
    roadqa_audit($db, $user['id'], $user['display_name'], 'password_changed', 'user', $user['id']);
    $_SESSION['must_change_password'] = false;
    roadqa_flash('success', 'Password updated.');
    roadqa_redirect('dashboard');
}

function roadqa_create_team_member(PDO $db, array $admin): void
{
    $name = trim((string)($_POST['display_name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $role = (string)($_POST['role'] ?? 'tasker');
    if (!in_array($role, ['admin', 'tasker'], true)) {
        roadqa_flash('error', 'Choose either an administrator or tasker role.');
        roadqa_redirect('team');
    }
    if ($name === '' || strlen($name) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        roadqa_flash('error', 'Enter a team member name and valid email address.');
        roadqa_redirect('team');
    }
    $temporaryPassword = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    try {
        $statement = $db->prepare(
            "INSERT INTO users(email, display_name, password_hash, role, is_active, must_change_password,
                               created_by, created_at, updated_at)
             VALUES(:email, :display_name, :password_hash, :role, 1, 1, :created_by, :created_at, :updated_at)"
        );
        $now = roadqa_now();
        $statement->execute([
            ':email' => $email,
            ':display_name' => $name,
            ':password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
            ':role' => $role,
            ':created_by' => $admin['id'],
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
    } catch (PDOException $error) {
        if (str_contains(strtolower($error->getMessage()), 'unique')) {
            roadqa_flash('error', 'An account already uses that email address.');
            roadqa_redirect('team');
        }
        throw $error;
    }
    $id = (int)$db->lastInsertId();
    roadqa_audit($db, $admin['id'], $admin['display_name'], $role . '_created', 'user', $id,
        ['email' => $email]);
    $_SESSION['new_team_credentials'] = [
        'email' => $email,
        'password' => $temporaryPassword,
        'role' => $role,
    ];
    roadqa_redirect('team');
}

function roadqa_create_work_item(PDO $db, array $admin): void
{
    $title = trim((string)($_POST['title'] ?? ''));
    $externalRef = trim((string)($_POST['external_ref'] ?? ''));
    $instructions = trim((string)($_POST['instructions'] ?? ''));
    $taskerId = filter_var($_POST['tasker_id'] ?? null, FILTER_VALIDATE_INT);
    if ($title === '' || strlen($title) > 160 || strlen($externalRef) > 160 || strlen($instructions) > 5000) {
        roadqa_flash('error', 'Enter a task title (up to 160 characters); references and instructions must be within their limits.');
        roadqa_redirect('tasks');
    }
    if (!$taskerId) {
        roadqa_flash('error', 'Choose an active tasker.');
        roadqa_redirect('tasks');
    }
    $taskerQuery = $db->prepare("SELECT id FROM users WHERE id = :id AND role = 'tasker' AND is_active = 1");
    $taskerQuery->execute([':id' => $taskerId]);
    if (!$taskerQuery->fetchColumn()) {
        roadqa_flash('error', 'The selected tasker is not active.');
        roadqa_redirect('tasks');
    }
    $now = roadqa_now();
    $statement = $db->prepare(
        "INSERT INTO work_items(title, external_ref, instructions, tasker_id, created_by, status, created_at, updated_at)
         VALUES(:title, :external_ref, :instructions, :tasker_id, :created_by, 'pending', :created_at, :updated_at)"
    );
    $statement->execute([
        ':title' => $title,
        ':external_ref' => $externalRef,
        ':instructions' => $instructions,
        ':tasker_id' => $taskerId,
        ':created_by' => $admin['id'],
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);
    $id = (int)$db->lastInsertId();
    roadqa_audit($db, $admin['id'], $admin['display_name'], 'work_item_created', 'work_item', $id,
        ['tasker_id' => $taskerId]);
    roadqa_flash('success', 'Work item assigned.');
    roadqa_redirect('task', ['id' => $id]);
}

function roadqa_submit_work(PDO $db, array $tasker): void
{
    $id = filter_var($_POST['work_item_id'] ?? null, FILTER_VALIDATE_INT);
    $raw = trim((string)($_POST['annotation_json'] ?? ''));
    if (!$id || $raw === '' || strlen($raw) > 2_000_000) {
        roadqa_flash('error', 'Choose a work item and submit JSON up to 2 MB.');
        roadqa_redirect('tasks');
    }
    try {
        $decoded = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        roadqa_flash('error', 'Annotation content must be valid JSON.');
        roadqa_redirect('task', ['id' => $id]);
    }
    if (!is_array($decoded)) {
        roadqa_flash('error', 'Annotation content must be a JSON object or array.');
        roadqa_redirect('task', ['id' => $id]);
    }
    roadqa_begin_write_transaction($db);
    try {
        $query = $db->prepare(
            'SELECT id, status, revision FROM work_items WHERE id = :id AND tasker_id = :tasker_id'
            . roadqa_for_update_clause($db)
        );
        $query->execute([':id' => $id, ':tasker_id' => $tasker['id']]);
        $item = $query->fetch();
        if (!$item) {
            $db->rollBack();
            http_response_code(404);
            throw new RuntimeException('Work item not found.');
        }
        if (!in_array($item['status'], ['pending', 'corrections_needed'], true)) {
            $db->rollBack();
            roadqa_flash('error', 'This work item cannot be submitted in its current state.');
            roadqa_redirect('task', ['id' => $id]);
        }
        $revision = (int)$item['revision'] + 1;
        $now = roadqa_now();
        $db->prepare(
            'INSERT INTO work_revisions(work_item_id, revision, submitted_by, annotation_json, created_at)
             VALUES(:work_item_id, :revision, :submitted_by, :annotation_json, :created_at)'
        )->execute([
            ':work_item_id' => $id,
            ':revision' => $revision,
            ':submitted_by' => $tasker['id'],
            ':annotation_json' => $raw,
            ':created_at' => $now,
        ]);
        $db->prepare(
            "UPDATE work_items SET annotation_json = :annotation_json, revision = :revision,
                                   status = 'pending', submitted_at = :submitted_at, updated_at = :updated_at
             WHERE id = :id"
        )->execute([
            ':annotation_json' => $raw,
            ':revision' => $revision,
            ':submitted_at' => $now,
            ':updated_at' => $now,
            ':id' => $id,
        ]);
        roadqa_audit($db, $tasker['id'], $tasker['display_name'], 'work_submitted', 'work_item', $id,
            ['revision' => $revision]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    roadqa_flash('success', 'Annotation submitted for review. The previous revision remains in the history.');
    roadqa_redirect('task', ['id' => $id]);
}

function roadqa_review_work(PDO $db, array $admin): void
{
    $id = filter_var($_POST['work_item_id'] ?? null, FILTER_VALIDATE_INT);
    $nextStatus = (string)($_POST['status'] ?? '');
    $feedback = trim((string)($_POST['feedback'] ?? ''));
    if (!$id || !in_array($nextStatus, ['reviewed', 'good', 'corrections_needed', 'rejected'], true)) {
        roadqa_flash('error', 'Choose a valid review status.');
        roadqa_redirect('tasks');
    }
    if (strlen($feedback) > 5000 || in_array($nextStatus, ['corrections_needed', 'rejected'], true) && $feedback === '') {
        roadqa_flash('error', 'Provide feedback (up to 5,000 characters) for corrections or rejection.');
        roadqa_redirect('task', ['id' => $id]);
    }
    roadqa_begin_write_transaction($db);
    try {
        $query = $db->prepare(
            'SELECT id, status, annotation_json FROM work_items WHERE id = :id'
            . roadqa_for_update_clause($db)
        );
        $query->execute([':id' => $id]);
        $item = $query->fetch();
        if (!$item) {
            $db->rollBack();
            http_response_code(404);
            throw new RuntimeException('Work item not found.');
        }
        $allowedNextStatuses = $item['status'] === 'pending'
            ? ['reviewed']
            : ($item['status'] === 'reviewed' ? ['good', 'corrections_needed', 'rejected'] : []);
        if (!$item['annotation_json'] || !in_array($nextStatus, $allowedNextStatuses, true)) {
            $db->rollBack();
            roadqa_flash('error', 'Review work in order: mark it reviewed first, then choose its final outcome.');
            roadqa_redirect('task', ['id' => $id]);
        }
        $now = roadqa_now();
        $db->prepare(
            'INSERT INTO work_reviews(work_item_id, reviewer_id, previous_status, status, feedback, created_at)
             VALUES(:work_item_id, :reviewer_id, :previous_status, :status, :feedback, :created_at)'
        )->execute([
            ':work_item_id' => $id,
            ':reviewer_id' => $admin['id'],
            ':previous_status' => $item['status'],
            ':status' => $nextStatus,
            ':feedback' => $feedback,
            ':created_at' => $now,
        ]);
        $db->prepare('UPDATE work_items SET status = :status, updated_at = :updated_at WHERE id = :id')
            ->execute([':status' => $nextStatus, ':updated_at' => $now, ':id' => $id]);
        roadqa_audit($db, $admin['id'], $admin['display_name'], 'work_reviewed', 'work_item', $id,
            ['status' => $nextStatus]);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    roadqa_flash('success', 'Review saved to the audit history.');
    roadqa_redirect('task', ['id' => $id]);
}

function roadqa_run_work_qa(PDO $db, array $admin): void
{
    $id = filter_var($_POST['work_item_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) {
        roadqa_flash('error', 'Invalid work item.');
        roadqa_redirect('tasks');
    }
    $query = $db->prepare('SELECT annotation_json FROM work_items WHERE id = :id');
    $query->execute([':id' => $id]);
    $raw = $query->fetchColumn();
    if (!is_string($raw) || $raw === '') {
        roadqa_flash('error', 'This work item has no submitted annotation to validate.');
        roadqa_redirect('task', ['id' => $id]);
    }
    try {
        $request = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($request)) {
            throw new InvalidArgumentException('Submitted annotation must be a JSON object.');
        }
        $report = roadqa_validate_with_engine($request);
        $reportId = roadqa_store_report($db, $admin['id'], $report, $id);
    } catch (Throwable $error) {
        roadqa_flash('error', 'QA validation failed: ' . $error->getMessage());
        roadqa_redirect('task', ['id' => $id]);
    }
    roadqa_audit($db, $admin['id'], $admin['display_name'], 'qa_report_created', 'qa_report', $reportId,
        ['work_item_id' => $id, 'verdict' => $report['verdict'] ?? 'NOT IMPLEMENTED']);
    roadqa_flash('success', 'QA report saved. Verdict: ' . (string)($report['verdict'] ?? 'NOT IMPLEMENTED'));
    roadqa_redirect('task', ['id' => $id]);
}

function roadqa_run_manual_qa(PDO $db, array $admin): void
{
    $raw = trim((string)($_POST['annotations_json'] ?? ''));
    if ($raw === '' || strlen($raw) > 2_000_000) {
        roadqa_flash('error', 'Enter normalized annotation JSON up to 2 MB.');
        roadqa_redirect('qa');
    }
    try {
        $request = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($request)) {
            throw new InvalidArgumentException('QA input must be a JSON object.');
        }
        $report = roadqa_validate_with_engine($request);
        $reportId = roadqa_store_report($db, $admin['id'], $report);
    } catch (Throwable $error) {
        roadqa_flash('error', 'QA validation failed: ' . $error->getMessage());
        roadqa_redirect('qa');
    }
    roadqa_audit($db, $admin['id'], $admin['display_name'], 'qa_report_created', 'qa_report', $reportId,
        ['verdict' => $report['verdict'] ?? 'NOT IMPLEMENTED']);
    roadqa_redirect('report', ['id' => $reportId]);
}

function roadqa_load_segments_schema(): void
{
    $dataset = trim((string)($_POST['dataset'] ?? ''));
    if ($dataset === '') {
        roadqa_flash('error', 'Enter a Segments.ai dataset identifier.');
        roadqa_redirect('qa');
    }
    try {
        $result = roadqa_engine_request('GET', '/api/segments/schema?' . http_build_query(['dataset' => $dataset]));
    } catch (Throwable $error) {
        roadqa_flash('error', 'Could not load Segments.ai schema: ' . $error->getMessage());
        roadqa_redirect('qa');
    }
    $_SESSION['segments_result'] = ['type' => 'schema', 'result' => $result];
    roadqa_flash('success', 'Dataset schema loaded.');
    roadqa_redirect('qa');
}

function roadqa_load_segments_samples(): void
{
    $dataset = trim((string)($_POST['dataset'] ?? ''));
    if ($dataset === '') {
        roadqa_flash('error', 'Enter a Segments.ai dataset identifier.');
        roadqa_redirect('qa');
    }
    try {
        $result = roadqa_engine_request('GET', '/api/segments/samples?' . http_build_query(['dataset' => $dataset]));
    } catch (Throwable $error) {
        roadqa_flash('error', 'Could not load Segments.ai samples: ' . $error->getMessage());
        roadqa_redirect('qa');
    }
    $_SESSION['segments_result'] = ['type' => 'samples', 'result' => $result];
    roadqa_flash('success', 'Sample list loaded.');
    roadqa_redirect('qa');
}

function roadqa_validate_segments_sample(PDO $db, array $admin): void
{
    $dataset = trim((string)($_POST['dataset'] ?? ''));
    $sampleUuid = trim((string)($_POST['sample_uuid'] ?? ''));
    $labelset = trim((string)($_POST['labelset'] ?? 'ground-truth')) ?: 'ground-truth';
    if ($dataset === '' || $sampleUuid === '') {
        roadqa_flash('error', 'Enter both the dataset identifier and sample UUID.');
        roadqa_redirect('qa');
    }
    $parameters = ['dataset' => $dataset, 'sample_uuid' => $sampleUuid, 'labelset' => $labelset];
    $batch = filter_var($_POST['batch'] ?? null, FILTER_VALIDATE_INT);
    if ($batch !== false && $batch !== null) {
        $parameters['batch'] = $batch;
    }
    try {
        $report = roadqa_engine_request('GET', '/api/segments/validate?' . http_build_query($parameters));
        $reportId = roadqa_store_report(
            $db,
            $admin['id'],
            $report,
            null,
            'segments_sample',
            $dataset . ' · ' . $sampleUuid
        );
    } catch (Throwable $error) {
        roadqa_flash('error', 'Segments.ai validation failed: ' . $error->getMessage());
        roadqa_redirect('qa');
    }
    roadqa_audit($db, $admin['id'], $admin['display_name'], 'qa_report_created', 'qa_report', $reportId,
        ['source' => 'segments_sample', 'dataset' => $dataset, 'sample_uuid' => $sampleUuid]);
    roadqa_redirect('report', ['id' => $reportId]);
}

function roadqa_upload_label(PDO $db, array $admin): void
{
    $label = $_FILES['label_file'] ?? null;
    $sample = $_FILES['sample_file'] ?? null;
    if (!is_array($label) || ($label['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_uploaded_file((string)$label['tmp_name'])) {
        roadqa_flash('error', 'Choose a valid exported label JSON file.');
        roadqa_redirect('qa');
    }
    if ((int)$label['size'] > 160_000_000) {
        roadqa_flash('error', 'Label upload exceeds the 160 MB portal limit.');
        roadqa_redirect('qa');
    }
    if ($sample && ($sample['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        && (($sample['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$sample['tmp_name']))) {
        roadqa_flash('error', 'Sample context upload is invalid.');
        roadqa_redirect('qa');
    }
    if ($sample && ($sample['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
        && (int)$sample['size'] > 160_000_000) {
        roadqa_flash('error', 'Sample context upload exceeds the 160 MB portal limit.');
        roadqa_redirect('qa');
    }
    $dataset = trim((string)($_POST['dataset'] ?? ''));
    $batch = filter_var($_POST['batch'] ?? null, FILTER_VALIDATE_INT);
    $samplePath = $sample && ($sample['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
        ? (string)$sample['tmp_name'] : null;
    $sampleName = $samplePath !== null ? (string)$sample['name'] : null;
    try {
        $report = roadqa_validate_uploaded_label(
            (string)$label['tmp_name'],
            (string)$label['name'],
            $samplePath,
            $sampleName,
            $dataset !== '' ? $dataset : null,
            $batch !== false && $batch !== null ? $batch : null
        );
        $reportId = roadqa_store_report(
            $db,
            $admin['id'],
            $report,
            null,
            'uploaded_label',
            (string)$label['name']
        );
    } catch (Throwable $error) {
        roadqa_flash('error', 'Label validation failed: ' . $error->getMessage());
        roadqa_redirect('qa');
    }
    roadqa_audit($db, $admin['id'], $admin['display_name'], 'qa_report_created', 'qa_report', $reportId,
        ['source' => 'uploaded_label', 'filename' => basename((string)$label['name'])]);
    roadqa_redirect('report', ['id' => $reportId]);
}

function roadqa_import_report(PDO $db, array $admin): void
{
    $file = $_FILES['report_file'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_uploaded_file((string)$file['tmp_name'])) {
        roadqa_flash('error', 'Choose a valid RoadQA report JSON file.');
        roadqa_redirect('qa');
    }
    if ((int)$file['size'] > 10_000_000) {
        roadqa_flash('error', 'Report file exceeds the 10 MB limit.');
        roadqa_redirect('qa');
    }
    try {
        $report = json_decode((string)file_get_contents((string)$file['tmp_name']), true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        roadqa_flash('error', 'Report JSON could not be parsed.');
        roadqa_redirect('qa');
    }
    if (!is_array($report) || !isset($report['findings']) || !is_array($report['findings'])) {
        roadqa_flash('error', 'This file is not a RoadQA report: a findings array is required.');
        roadqa_redirect('qa');
    }
    $reportId = roadqa_store_report(
        $db,
        $admin['id'],
        $report,
        null,
        'imported_legacy',
        (string)$file['name']
    );
    roadqa_audit($db, $admin['id'], $admin['display_name'], 'qa_report_imported', 'qa_report', $reportId,
        ['filename' => basename((string)$file['name']), 'verdict' => $report['verdict'] ?? 'not supplied']);
    roadqa_redirect('report', ['id' => $reportId]);
}

function roadqa_propose_correction(PDO $db, array $admin): void
{
    $originalRaw = trim((string)($_POST['original_json'] ?? ''));
    $proposedRaw = trim((string)($_POST['proposed_json'] ?? ''));
    $reason = trim((string)($_POST['reason'] ?? ''));
    $workItemRaw = trim((string)($_POST['work_item_id'] ?? ''));
    $reportRaw = trim((string)($_POST['qa_report_id'] ?? ''));
    if ($originalRaw === '' || $proposedRaw === '' || strlen($originalRaw) > 1_000_000
        || strlen($proposedRaw) > 1_000_000 || $reason === '' || strlen($reason) > 5000) {
        roadqa_flash('error', 'Provide original and proposed JSON (up to 1 MB each) and a reason up to 5,000 characters.');
        roadqa_redirect('qa');
    }
    $workItemId = $workItemRaw === '' ? null : filter_var($workItemRaw, FILTER_VALIDATE_INT);
    $reportId = $reportRaw === '' ? null : filter_var($reportRaw, FILTER_VALIDATE_INT);
    if ($workItemId === false || $workItemId !== null && $workItemId < 1
        || $reportId === false || $reportId !== null && $reportId < 1) {
        roadqa_flash('error', 'Related work item and report IDs must be positive integers.');
        roadqa_redirect('qa');
    }
    try {
        $originalObject = json_decode($originalRaw, false, 128, JSON_THROW_ON_ERROR);
        $proposedObject = json_decode($proposedRaw, false, 128, JSON_THROW_ON_ERROR);
        if (!$originalObject instanceof stdClass || !$proposedObject instanceof stdClass) {
            throw new InvalidArgumentException('Correction values must each be JSON objects.');
        }
        if ($originalObject == $proposedObject) {
            throw new InvalidArgumentException('The proposed correction must differ from the original object.');
        }
    } catch (JsonException $error) {
        roadqa_flash('error', 'Both correction values must contain valid JSON.');
        roadqa_redirect('qa');
    } catch (InvalidArgumentException $error) {
        roadqa_flash('error', $error->getMessage());
        roadqa_redirect('qa');
    }

    if ($workItemId !== null) {
        $query = $db->prepare('SELECT 1 FROM work_items WHERE id = :id');
        $query->execute([':id' => $workItemId]);
        if (!$query->fetchColumn()) {
            roadqa_flash('error', 'The related work item was not found.');
            roadqa_redirect('qa');
        }
    }
    if ($reportId !== null) {
        $query = $db->prepare('SELECT 1 FROM qa_reports WHERE id = :id');
        $query->execute([':id' => $reportId]);
        if (!$query->fetchColumn()) {
            roadqa_flash('error', 'The related QA report was not found.');
            roadqa_redirect('qa');
        }
    }

    roadqa_begin_write_transaction($db);
    try {
        $statement = $db->prepare(
            "INSERT INTO correction_proposals(
                work_item_id, qa_report_id, original_json, proposed_json, reason, status,
                created_by, created_by_label, decision_feedback, created_at
             ) VALUES(
                :work_item_id, :qa_report_id, :original_json, :proposed_json, :reason, 'pending',
                :created_by, :created_by_label, '', :created_at
             )"
        );
        $statement->execute([
            ':work_item_id' => $workItemId,
            ':qa_report_id' => $reportId,
            ':original_json' => json_encode($originalObject, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ':proposed_json' => json_encode($proposedObject, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ':reason' => $reason,
            ':created_by' => $admin['id'],
            ':created_by_label' => $admin['display_name'],
            ':created_at' => roadqa_now(),
        ]);
        $proposalId = (int)$db->lastInsertId();
        roadqa_audit(
            $db,
            (int)$admin['id'],
            (string)$admin['display_name'],
            'correction_proposed',
            'correction',
            $proposalId,
            ['work_item_id' => $workItemId, 'qa_report_id' => $reportId, 'original_modified' => false]
        );
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    roadqa_flash('success', 'Correction proposal recorded for review. The original annotation was not changed.');
    roadqa_redirect('qa');
}

function roadqa_approve_correction(PDO $db, array $admin): void
{
    roadqa_decide_correction($db, $admin, 'approved');
}

function roadqa_reject_correction(PDO $db, array $admin): void
{
    roadqa_decide_correction($db, $admin, 'rejected');
}

function roadqa_decide_correction(PDO $db, array $admin, string $decision): void
{
    $id = filter_var($_POST['proposal_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        roadqa_flash('error', 'Choose a valid correction proposal.');
        roadqa_redirect('qa');
    }
    $feedback = trim((string)($_POST['decision_feedback'] ?? ''));
    if (!in_array($decision, ['approved', 'rejected'], true)
        || strlen($feedback) > 5000 || $decision === 'rejected' && $feedback === '') {
        roadqa_flash('error', 'Provide a decision and, when rejecting, a reason of up to 5,000 characters.');
        roadqa_redirect('qa');
    }
    roadqa_begin_write_transaction($db);
    try {
        $query = $db->prepare(
            'SELECT status FROM correction_proposals WHERE id = :id' . roadqa_for_update_clause($db)
        );
        $query->execute([':id' => $id]);
        $status = $query->fetchColumn();
        if ($status === false || $status !== 'pending') {
            $db->rollBack();
            roadqa_flash('error', 'Only a pending correction proposal can be decided.');
            roadqa_redirect('qa');
        }
        $now = roadqa_now();
        $db->prepare(
            'UPDATE correction_proposals
             SET status = :status, reviewed_by = :reviewed_by, reviewed_by_label = :reviewed_by_label,
                 decision_feedback = :decision_feedback, reviewed_at = :reviewed_at
             WHERE id = :id'
        )->execute([
            ':status' => $decision,
            ':reviewed_by' => $admin['id'],
            ':reviewed_by_label' => $admin['display_name'],
            ':decision_feedback' => $feedback,
            ':reviewed_at' => $now,
            ':id' => $id,
        ]);
        roadqa_audit(
            $db,
            (int)$admin['id'],
            (string)$admin['display_name'],
            'correction_' . $decision,
            'correction',
            $id,
            ['original_modified' => false, 'decision_feedback' => $feedback]
        );
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
    $outcome = $decision === 'approved' ? 'approved' : 'rejected';
    roadqa_flash('success', 'Correction proposal ' . $outcome . ' in the audit trail only. The original annotation was not changed.');
    roadqa_redirect('qa');
}
