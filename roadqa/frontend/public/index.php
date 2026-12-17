<?php
declare(strict_types=1);

$appDirectory = null;
foreach ([
    dirname(__DIR__) . '/app',
    __DIR__ . '/app',
    __DIR__ . '/frontend/app',
] as $candidate) {
    if (is_dir($candidate) && is_file($candidate . '/bootstrap.php')) {
        $appDirectory = $candidate;
        break;
    }
}
if ($appDirectory === null) {
    error_log('RoadQA app files were not found beside the public entry point.');
    http_response_code(500);
    exit('RoadQA could not find its app files. Upload frontend/app as htdocs/app and the contents of frontend/public directly into htdocs.');
}
require_once $appDirectory . '/bootstrap.php';
require_once $appDirectory . '/actions.php';
require_once $appDirectory . '/views.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store, private');
if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off'
    || roadqa_env('ROADQA_FORCE_HTTPS', '') === '1') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

$configProblems = roadqa_config_problems();
if ($configProblems) {
    http_response_code(503);
    roadqa_page_start('Server configuration', '', null);
    echo '<section class="auth-card"><span class="eyebrow">SERVER SETUP REQUIRED</span>';
    echo '<h2>Configure RoadQA before sign-in</h2>';
    echo '<p class="auth-intro">The portal is closed until its required security settings are present.</p><ul class="setup-list">';
    foreach ($configProblems as $problem) {
        echo '<li>' . roadqa_h($problem) . '</li>';
    }
    echo '</ul><p class="auth-hint">Set these values in app/config.php or the web server environment. On InfinityFree, import the RoadQA MySQL schema before opening the site. Do not expose the portal publicly until setup is complete.</p></section>';
    roadqa_page_end();
    exit;
}

try {
    $db = require $appDirectory . '/db.php';
} catch (Throwable $error) {
    error_log('RoadQA portal database unavailable: ' . $error->getMessage());
    http_response_code(503);
    roadqa_page_start('Database unavailable', '', null);
    echo '<section class="auth-card"><span class="eyebrow">DATABASE SETUP</span>';
    echo '<h2>Portal storage is unavailable</h2><p class="auth-intro">The database could not be opened. Check the configured PDO driver and database credentials, and confirm the MySQL schema was imported when using MySQL.</p></section>';
    roadqa_page_end();
    exit;
}

$user = roadqa_current_user($db);
$page = trim((string)($_GET['page'] ?? ($user ? 'dashboard' : 'login')));
$page = preg_match('/^[a-z-]+$/', $page) === 1 ? $page : 'login';
$errorMessage = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if ($user && $user['must_change_password']
            && !in_array($_POST['action'] ?? '', ['change_password', 'logout'], true)) {
            roadqa_flash('error', 'Change your temporary password before continuing.');
            roadqa_redirect('change-password');
        }
        roadqa_post($db, $user);
    } catch (Throwable $error) {
        $errorMessage = $error->getMessage();
        if ($error instanceof PDOException || $error instanceof JsonException) {
            error_log('RoadQA portal request failed: ' . $error->getMessage());
            $errorMessage = 'The request could not be completed. Check the form and try again.';
        }
    }
}

$user = roadqa_current_user($db);
if ($user && $user['must_change_password'] && $page !== 'change-password') {
    roadqa_redirect('change-password');
}
if ($user && in_array($page, ['login', 'setup'], true)) {
    roadqa_redirect('dashboard');
}
if (!$user && !in_array($page, ['login', 'setup'], true)) {
    roadqa_redirect('login');
}
if ($page === 'setup' && roadqa_has_admin($db)) {
    roadqa_redirect('login');
}

if ($page === 'export-corrections') {
    if (!$user || $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Administrator access is required.');
    }
    $count = (int)$db->query(
        "SELECT COUNT(*) FROM correction_proposals WHERE status = 'approved'"
    )->fetchColumn();
    $statement = $db->query(
        "SELECT id, work_item_id, qa_report_id, original_json, proposed_json, reason,
                created_by_label, reviewed_by_label, created_at, reviewed_at, decision_feedback
         FROM correction_proposals WHERE status = 'approved' ORDER BY id"
    );
    roadqa_audit(
        $db,
        (int)$user['id'],
        (string)$user['display_name'],
        'correction_exported',
        'correction_export',
        null,
        ['approved_count' => $count, 'source_annotations_modified' => false]
    );
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="roadqa-approved-corrections.json"');
    echo '{"notice":"Approved proposals are audit records only; source annotations were not modified.","corrections":[';
    $first = true;
    while ($row = $statement->fetch()) {
        $item = [
            'id' => (int)$row['id'],
            'work_item_id' => $row['work_item_id'] === null ? null : (int)$row['work_item_id'],
            'qa_report_id' => $row['qa_report_id'] === null ? null : (int)$row['qa_report_id'],
            'original' => json_decode($row['original_json'], false, 128, JSON_THROW_ON_ERROR),
            'proposed' => json_decode($row['proposed_json'], false, 128, JSON_THROW_ON_ERROR),
            'reason' => $row['reason'],
            'proposed_by' => $row['created_by_label'],
            'approved_by' => $row['reviewed_by_label'],
            'created_at' => $row['created_at'],
            'approved_at' => $row['reviewed_at'],
            'decision_feedback' => $row['decision_feedback'],
            'applied_to_source' => false,
        ];
        if (!$first) {
            echo ',';
        }
        echo json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $first = false;
    }
    echo ']}';
    exit;
}

if ($page === 'export-report') {
    if (!$user || $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Administrator access is required.');
    }
    $reportId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $savedReport = $reportId ? roadqa_get_report($db, $reportId) : null;
    if (!$savedReport) {
        http_response_code(404);
        exit('QA report not found.');
    }
    roadqa_audit($db, $user['id'], $user['display_name'], 'qa_report_exported', 'qa_report',
        $savedReport['id'], ['format' => ($_GET['format'] ?? '') === 'csv' ? 'csv' : 'json']);
    if (($_GET['format'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="roadqa-findings-' . $savedReport['id'] . '.csv"');
        $output = fopen('php://output', 'wb');
        if ($output === false) {
            http_response_code(500);
            exit('Could not export this report.');
        }
        fputcsv($output, ['status', 'severity', 'rule_id', 'annotation_id', 'category', 'message', 'source_ref', 'evidence']);
        foreach (($savedReport['report']['findings'] ?? []) as $finding) {
            $values = [
                $finding['status'] ?? '',
                $finding['severity'] ?? '',
                $finding['rule_id'] ?? '',
                $finding['annotation_id'] ?? '',
                $finding['category'] ?? '',
                $finding['message'] ?? '',
                $finding['source_ref'] ?? '',
                json_encode($finding['evidence'] ?? [], JSON_UNESCAPED_SLASHES),
            ];
            foreach ($values as &$value) {
                $value = (string)$value;
                if (preg_match('/^[\s]*[=+\-@]/', $value) === 1) {
                    $value = "'" . $value;
                }
            }
            unset($value);
            fputcsv($output, $values);
        }
        fclose($output);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="roadqa-report-' . $savedReport['id'] . '.json"');
    echo json_encode($savedReport['report'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

$flash = roadqa_take_flash();
roadqa_render_page($db, $page, $user, $flash, $errorMessage);
