<?php
declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
putenv('ROADQA_APP_SECRET=' . bin2hex(random_bytes(32)));

$appPath = dirname(__DIR__, 2) . '/frontend/app';
require_once $appPath . '/bootstrap.php';
roadqa_configure_session();
require_once $appPath . '/actions.php';
require_once $appPath . '/views.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
}

$secret = roadqa_env('ROADQA_APP_SECRET', '') ?? '';
$_SESSION['roadqa_admin_setup_code'] = [
    'hash' => hash_hmac('sha256', '12345678', $secret),
    'email' => 'admin@example.com',
    'expires_at' => time() + 600,
    'attempts' => 0,
];
expect(roadqa_setup_code_pending(), 'A fresh code should be pending.');
expect(roadqa_setup_code_email() === 'admin@example.com', 'The code should remain bound to its requested email.');
expect(!roadqa_verify_admin_setup_code('00000000'), 'A wrong code should be rejected.');
expect($_SESSION['roadqa_admin_setup_code']['attempts'] === 1, 'Wrong attempts should be counted.');
expect(roadqa_verify_admin_setup_code('12345678'), 'The correct code should be accepted.');
expect(!isset($_SESSION['roadqa_admin_setup_code']), 'A successful code should be consumed.');
expect(!roadqa_verify_admin_setup_code('12345678'), 'A consumed code should not be reusable.');

$_SESSION['roadqa_admin_setup_code'] = [
    'hash' => hash_hmac('sha256', '12345678', $secret),
    'email' => 'admin@example.com',
    'expires_at' => time() - 1,
    'attempts' => 0,
];
expect(!roadqa_setup_code_pending(), 'An expired code should be rejected.');
expect(!isset($_SESSION['roadqa_admin_setup_code']), 'An expired code should be cleared.');

$_SESSION['roadqa_admin_setup_code'] = [
    'hash' => hash_hmac('sha256', '12345678', $secret),
    'email' => 'admin@example.com',
    'expires_at' => time() + 600,
    'attempts' => 4,
];
expect(!roadqa_verify_admin_setup_code('00000000'), 'The fifth wrong attempt should be rejected.');
expect(!isset($_SESSION['roadqa_admin_setup_code']), 'The code should be cleared after five attempts.');

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec(
    'CREATE TABLE login_attempts (
        attempt_key TEXT PRIMARY KEY,
        failures INTEGER NOT NULL,
        window_started_at INTEGER NOT NULL,
        locked_until INTEGER NOT NULL DEFAULT 0
    )'
);
expect(roadqa_allow_admin_setup_email($db, 'admin@example.com', 1000), 'The first request should be allowed.');
expect(!roadqa_allow_admin_setup_email($db, 'admin@example.com', 1059), 'A resend within 60 seconds should be blocked.');
expect(roadqa_allow_admin_setup_email($db, 'admin@example.com', 1060), 'A resend after 60 seconds should be allowed.');
expect(roadqa_allow_admin_setup_email($db, 'admin@example.com', 1120), 'The third request should be allowed.');
expect(roadqa_allow_admin_setup_email($db, 'admin@example.com', 1180), 'The fourth request should be allowed.');
expect(roadqa_allow_admin_setup_email($db, 'admin@example.com', 1240), 'The fifth request should be allowed.');
expect(!roadqa_allow_admin_setup_email($db, 'admin@example.com', 1300), 'A sixth request in an hour should be blocked.');
expect(roadqa_allow_admin_setup_email($db, 'admin@example.com', 4600), 'A request after the hourly window should be allowed.');

putenv('ROADQA_MAIL_USERNAME=sender@example.com');
putenv('ROADQA_MAIL_PASSWORD=private-test-value');
putenv('ROADQA_MAIL_HOST=smtp.gmail.com');
putenv('ROADQA_MAIL_PORT=587');
putenv('ROADQA_ADMIN_EMAIL');
expect(roadqa_setup_default_email() === '', 'The admin email should be entered by the user by default.');
putenv('ROADQA_ADMIN_EMAIL=admin@example.com');
expect(roadqa_setup_default_email() === 'admin@example.com', 'An optional configured admin email should prefill the form.');
expect(roadqa_setup_mail_ready(), 'Complete mail settings and the installed autoloader should enable setup.');
$db->exec('CREATE TABLE users (role TEXT NOT NULL, email TEXT NOT NULL)');
$db->prepare('INSERT INTO users(role, email) VALUES(?, ?)')->execute(['admin', 'sender@example.com']);
expect(roadqa_admin_login_uses_smtp_sender($db), 'Legacy admins stored under the SMTP sender should be identified.');

$setupDb = new PDO('sqlite::memory:');
$setupDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$setupDb->exec('CREATE TABLE users (role TEXT NOT NULL, email TEXT NOT NULL)');
unset($_SESSION['roadqa_admin_setup_code']);
ob_start();
roadqa_render_auth($setupDb, 'setup', null, null);
$requestForm = ob_get_clean();
expect(str_contains($requestForm, 'name="email"'), 'First-admin setup should ask for the admin email.');
expect(str_contains($requestForm, 'Email me a verification code'), 'First-admin setup should offer email-code delivery.');

$_SESSION['roadqa_admin_setup_code'] = [
    'hash' => hash_hmac('sha256', '12345678', $secret),
    'email' => 'admin@example.com',
    'expires_at' => time() + 600,
    'attempts' => 0,
];
ob_start();
roadqa_render_auth($setupDb, 'setup', null, null);
$verificationForm = ob_get_clean();
expect(
    preg_match('/name="email" value="admin@example\.com"[^>]*readonly/', $verificationForm) === 1,
    'The verification form should bind the code to its requested email.'
);

echo 'Admin setup code tests passed.' . PHP_EOL;
