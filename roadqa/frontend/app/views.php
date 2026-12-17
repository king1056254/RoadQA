<?php
declare(strict_types=1);

function roadqa_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . roadqa_h(roadqa_csrf_token()) . '">';
}

function roadqa_status_text(string $status): string
{
    return [
        'pending' => 'Pending',
        'reviewed' => 'Reviewed',
        'good' => 'Good',
        'corrections_needed' => 'Corrections needed',
        'rejected' => 'Rejected',
    ][$status] ?? 'Unknown';
}

function roadqa_status_badge(string $status): string
{
    return '<span class="status status-' . roadqa_h($status) . '">' . roadqa_h(roadqa_status_text($status)) . '</span>';
}

function roadqa_page_start(string $title, string $active, ?array $user): void
{
    $name = $user ? (string)$user['display_name'] : 'RoadQA';
    $navigation = $user
        ? [
            'dashboard' => ['Overview', '⌂'],
            'tasks' => ['Work queue', '▤'],
        ]
        : [];
    if ($user && $user['role'] === 'admin') {
        $navigation['team'] = ['Team', '♙'];
        $navigation['qa'] = ['QA validation', '⌕'];
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="theme-color" content="#111c2c">';
    echo '<title>' . roadqa_h($title) . ' · RoadQA</title>';
    echo '<link rel="stylesheet" href="assets/app.css"></head><body>';
    echo '<div class="shell">';
    if ($user) {
        echo '<aside class="sidebar"><a class="brand" href="index.php?page=dashboard">';
        echo '<span class="brand-mark">R</span><span><b>RoadQA</b><small>QUALITY WORKSPACE</small></span></a>';
        echo '<p class="nav-caption">WORKSPACE</p><nav class="nav">';
        foreach ($navigation as $page => [$label, $icon]) {
            $class = $active === $page ? 'nav-item active' : 'nav-item';
            echo '<a class="' . $class . '" href="index.php?page=' . roadqa_h($page) . '">';
            echo '<span>' . roadqa_h($icon) . '</span>' . roadqa_h($label) . '</a>';
        }
        echo '</nav><div class="sidebar-bottom"><span class="online-dot"></span>';
        echo '<div><b>Private workspace</b><small>Role-based access enabled</small></div></div></aside>';
    } else {
        echo '<aside class="auth-aside"><a class="brand" href="index.php?page=login">';
        echo '<span class="brand-mark">R</span><span><b>RoadQA</b><small>ANNOTATION QUALITY</small></span></a>';
        echo '<div class="auth-aside-copy"><span class="eyebrow">ROAD ANNOTATION QUALITY</span>';
        echo '<h1>Better reviews.<br><em>Clearer outcomes.</em></h1>';
        echo '<p>Assign annotation work, review every submission, and keep a traceable history of corrections and decisions.</p>';
        echo '<div class="assurance"><span>✓</span> Work remains attributable to its tasker</div>';
        echo '<div class="assurance"><span>✓</span> Revisions and review decisions are retained</div>';
        echo '<div class="assurance"><span>✓</span> Source annotations are never silently changed</div></div>';
        echo '<div class="auth-aside-footer">ROADQA AI · PRIVATE TEAM PORTAL</div></aside>';
    }
    echo '<main class="' . ($user ? 'main' : 'auth-main') . '">';
    if ($user) {
        echo '<header class="topbar"><div><span class="crumb">Workspace</span><span class="crumb-sep">/</span>';
        echo '<strong>' . roadqa_h($title) . '</strong></div><div class="user-menu">';
        echo '<span class="role-chip">' . roadqa_h(ucfirst((string)$user['role'])) . '</span>';
        echo '<span class="user-name">' . roadqa_h($name) . '</span>';
        echo '<form method="post" action="index.php">' . roadqa_csrf_field();
        echo '<input type="hidden" name="action" value="logout"><button class="link-button" type="submit">Sign out</button></form></div></header>';
    }
}

function roadqa_page_end(): void
{
    echo '<footer class="footer"><span>RoadQA · Annotation review workspace</span>';
    echo '<span>Review actions are recorded · Source labels are not modified</span></footer>';
    echo '<script src="assets/portal.js" defer></script></main></div></body></html>';
}

function roadqa_render_flash(?array $flash, ?string $error): void
{
    if ($error !== null && $error !== '') {
        echo '<div class="alert alert-error" role="alert">' . roadqa_h($error) . '</div>';
    }
    if ($flash && isset($flash['message'])) {
        $type = ($flash['type'] ?? '') === 'success' ? 'success' : 'error';
        echo '<div class="alert alert-' . $type . '" role="status">' . roadqa_h((string)$flash['message']) . '</div>';
    }
}

function roadqa_render_auth(PDO $db, string $page, ?array $flash, ?string $error): void
{
    roadqa_page_start($page === 'setup' ? 'Administrator setup' : 'Sign in', '', null);
    echo '<section class="auth-card">';
    roadqa_render_flash($flash, $error);
    if ($page === 'setup' && !roadqa_has_admin($db)) {
        echo '<span class="eyebrow">SECURE INITIALIZATION</span><h2>Create your administrator account</h2>';
        echo '<p class="auth-intro">Enter the email address you will use to sign in. A one-time code will be sent from the configured Gmail account and expires after 10 minutes.</p>';
        if (!roadqa_setup_mail_ready()) {
            echo '<div class="alert alert-error">Email delivery is not configured. Update the private <code>frontend/app/config.local.php</code> file for Laragon, then reload this page.</div><ul class="setup-list">';
            foreach (roadqa_setup_mail_problems() as $problem) {
                echo '<li>' . roadqa_h($problem) . '</li>';
            }
            echo '</ul><p class="auth-hint">Never paste your Google App Password into the browser or a message.</p>';
        } elseif (roadqa_setup_code_pending()) {
            $setupEmail = roadqa_setup_code_email() ?? '';
            echo '<form method="post" action="index.php?page=setup" class="form-stack">';
            echo roadqa_csrf_field() . '<input type="hidden" name="action" value="setup_admin">';
            echo '<p class="form-help">The verification code is bound to this email address.</p>';
            echo roadqa_form_field('Administrator name', 'display_name', 'text', '', 'Required', 'required maxlength="100" autocomplete="name"');
            echo roadqa_form_field('Administrator email', 'email', 'email', $setupEmail, 'you@example.com', 'required readonly maxlength="254" autocomplete="email"');
            echo roadqa_form_field('Email verification code', 'setup_code', 'text', '', '8-digit code', 'required inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="one-time-code"');
            echo roadqa_form_field('Password', 'password', 'password', '', 'At least 6 characters', 'required minlength="6" autocomplete="new-password"');
            echo roadqa_form_field('Confirm password', 'password_confirmation', 'password', '', 'Repeat password', 'required minlength="6" autocomplete="new-password"');
            echo '<button class="button button-primary button-block" type="submit">Create administrator</button></form>';
            echo '<form method="post" action="index.php?page=setup" class="form-stack">';
            echo roadqa_csrf_field() . '<input type="hidden" name="action" value="send_admin_setup_code">';
            echo roadqa_form_field('Send a new code to', 'email', 'email', $setupEmail, 'you@example.com', 'required maxlength="254" autocomplete="email"');
            echo '<button class="button button-secondary button-block" type="submit">Send a new code</button></form>';
        } else {
            echo '<p class="auth-intro">Request a one-time verification code before creating the first administrator.</p>';
            echo '<form method="post" action="index.php?page=setup" class="form-stack">';
            echo roadqa_csrf_field() . '<input type="hidden" name="action" value="send_admin_setup_code">';
            echo roadqa_form_field('Administrator email', 'email', 'email', roadqa_setup_default_email(), 'you@example.com', 'required maxlength="254" autocomplete="email"');
            echo '<button class="button button-primary button-block" type="submit">Email me a verification code</button></form>';
        }
        echo '<p class="auth-switch"><a href="index.php?page=login">Return to sign in</a></p>';
    } else {
        echo '<span class="eyebrow">TEAM ACCESS</span><h2>Welcome back</h2>';
        echo '<p class="auth-intro">Sign in to review annotation work and team progress.</p>';
        echo '<form method="post" action="index.php?page=login" class="form-stack">';
        echo roadqa_csrf_field() . '<input type="hidden" name="action" value="login">';
        echo roadqa_form_field('Email address', 'email', 'email', '', 'you@company.com', 'required maxlength="254" autocomplete="username"');
        echo roadqa_form_field('Password', 'password', 'password', '', 'Enter your password', 'required autocomplete="current-password"');
        echo '<button class="button button-primary button-block" type="submit">Sign in</button></form>';
        if (!roadqa_has_admin($db)) {
            if (roadqa_setup_mail_ready()) {
                echo '<p class="auth-switch">First time here? <a href="index.php?page=setup">Set up the first administrator</a></p>';
            } else {
                echo '<p class="auth-hint">First-admin email setup needs private server configuration. Open <code>frontend/app/config.local.php</code> and set the Gmail sender username and Google App Password. The admin recipient is entered during setup.</p>';
            }
        } else {
            echo '<p class="auth-hint">Tasker accounts are provisioned by an administrator. Contact your team admin if you need access.</p>';
            if (roadqa_admin_login_uses_smtp_sender($db)) {
                echo '<p class="auth-hint">This administrator account was created before email entry was available. Sign in with the Gmail sender email configured on the server and the password you created.</p>';
            }
        }
    }
    echo '</section>';
    roadqa_page_end();
}

function roadqa_form_field(
    string $label,
    string $name,
    string $type,
    string $value,
    string $placeholder,
    string $attributes = ''
): string {
    return '<label class="field"><span>' . roadqa_h($label) . '</span><input type="' . roadqa_h($type)
        . '" name="' . roadqa_h($name) . '" value="' . roadqa_h($value) . '" placeholder="'
        . roadqa_h($placeholder) . '" ' . $attributes . '></label>';
}

function roadqa_count_items(PDO $db, string $where, array $parameters): int
{
    $statement = $db->prepare('SELECT COUNT(*) FROM work_items ' . $where);
    $statement->execute($parameters);
    return (int)$statement->fetchColumn();
}

function roadqa_list_items(PDO $db, array $user, int $limit = 100): array
{
    $sql = 'SELECT w.*, u.display_name AS tasker_name, u.email AS tasker_email
            FROM work_items w JOIN users u ON u.id = w.tasker_id';
    if ($user['role'] === 'tasker') {
        $sql .= ' WHERE w.tasker_id = :tasker_id';
    }
    $sql .= " ORDER BY CASE w.status
                WHEN 'corrections_needed' THEN 0 WHEN 'pending' THEN 1 WHEN 'reviewed' THEN 2
                WHEN 'rejected' THEN 3 ELSE 4 END, w.updated_at DESC LIMIT " . max(1, min(200, $limit));
    $statement = $db->prepare($sql);
    if ($user['role'] === 'tasker') {
        $statement->execute([':tasker_id' => $user['id']]);
    } else {
        $statement->execute();
    }
    return $statement->fetchAll();
}

function roadqa_render_work_table(array $items, bool $isAdmin): void
{
    if (!$items) {
        echo '<div class="empty-state"><span class="empty-icon">▤</span><h3>No work items yet</h3>';
        echo '<p>New assignments and submissions will appear here.</p></div>';
        return;
    }
    echo '<div class="table-wrap"><table><thead><tr><th>Work item</th>';
    if ($isAdmin) {
        echo '<th>Tasker</th>';
    }
    echo '<th>Status</th><th>Revision</th><th>Updated</th><th></th></tr></thead><tbody>';
    foreach ($items as $item) {
        $id = (int)$item['id'];
        $pendingHint = $item['status'] === 'pending'
            ? ((int)$item['revision'] === 0 ? ' · Not submitted' : ' · Awaiting review')
            : '';
        echo '<tr><td><a class="table-title" href="index.php?page=task&id=' . $id . '">' . roadqa_h($item['title']) . '</a>';
        echo '<small>' . roadqa_h($item['external_ref'] ?: 'No external reference') . '</small></td>';
        if ($isAdmin) {
            echo '<td>' . roadqa_h($item['tasker_name']) . '<small>' . roadqa_h($item['tasker_email']) . '</small></td>';
        }
        echo '<td>' . roadqa_status_badge((string)$item['status']) . '<small>' . roadqa_h(trim($pendingHint, ' ·')) . '</small></td>';
        echo '<td>R' . (int)$item['revision'] . '</td><td>' . roadqa_h((string)$item['updated_at']) . '</td>';
        echo '<td><a class="row-action" href="index.php?page=task&id=' . $id . '">Open →</a></td></tr>';
    }
    echo '</tbody></table></div>';
}

function roadqa_render_dashboard(PDO $db, array $user): void
{
    $isAdmin = $user['role'] === 'admin';
    $where = $isAdmin ? '' : ' WHERE tasker_id = :tasker_id';
    $params = $isAdmin ? [] : [':tasker_id' => $user['id']];
    $stats = [];
    foreach ([
        'pending' => 'Pending',
        'reviewed' => 'Reviewed',
        'corrections_needed' => 'Corrections needed',
        'good' => 'Good',
        'rejected' => 'Rejected',
    ] as $status => $label) {
        $stats[$status] = roadqa_count_items($db, $where . ($where === '' ? ' WHERE status = :status' : ' AND status = :status'),
            $params + [':status' => $status]);
    }
    $items = roadqa_list_items($db, $user, 8);
    echo '<div class="page-heading"><div><span class="eyebrow">TEAM OVERVIEW</span>';
    echo '<h1>' . ($isAdmin ? 'Review operations' : 'Your annotation work') . '</h1>';
    echo '<p>' . ($isAdmin ? 'Track submissions, reviews, corrections, and team activity.' : 'See your assigned items, review decisions, and requested corrections.') . '</p></div>';
    if ($isAdmin) {
        echo '<a class="button button-primary" href="index.php?page=tasks#new-task">＋ Assign work</a>';
    }
    echo '</div><div class="metric-grid">';
    foreach ($stats as $status => $count) {
        echo '<article class="metric-card"><span class="metric-label">' . roadqa_h(roadqa_status_text($status)) . '</span>';
        echo '<strong>' . $count . '</strong><small>' . ($status === 'pending' ? 'Assigned or awaiting review' : 'Work items') . '</small></article>';
    }
    echo '</div><section class="panel"><div class="panel-heading"><div><h2>Recent work</h2>';
    echo '<p>' . ($isAdmin ? 'Latest team items and their review state.' : 'Your latest assignments and submissions.') . '</p></div>';
    echo '<a class="text-link" href="index.php?page=tasks">View work queue →</a></div>';
    roadqa_render_work_table($items, $isAdmin);
    echo '</section>';
    if ($isAdmin) {
        $taskers = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'tasker' AND is_active = 1")->fetchColumn();
        echo '<div class="info-strip"><div><b>' . $taskers . ' active tasker' . ($taskers === 1 ? '' : 's') . '</b>';
        echo '<span>Manage accounts, temporary passwords, and task assignment.</span></div>';
        echo '<a class="text-link" href="index.php?page=team">Manage team →</a></div>';
    }
}

function roadqa_render_tasks(PDO $db, array $user): void
{
    $isAdmin = $user['role'] === 'admin';
    echo '<div class="page-heading"><div><span class="eyebrow">WORK QUEUE</span><h1>' . ($isAdmin ? 'Team work items' : 'Assigned to you') . '</h1>';
    echo '<p>' . ($isAdmin ? 'Review submitted annotations and track all tasker statuses.' : 'Submit annotation JSON and follow reviewer feedback.') . '</p></div></div>';
    if ($isAdmin) {
        $taskers = $db->query("SELECT id, display_name, email FROM users WHERE role = 'tasker' AND is_active = 1 ORDER BY display_name")->fetchAll();
        echo '<section class="panel form-panel" id="new-task"><div class="panel-heading"><div><h2>Assign a work item</h2>';
        echo '<p>Create a task for an active tasker. Their submissions and reviews stay attached to it.</p></div></div>';
        if (!$taskers) {
            echo '<div class="alert alert-info">Add a tasker account before assigning work. <a href="index.php?page=team">Manage team →</a></div>';
        } else {
            echo '<form method="post" action="index.php?page=tasks#new-task" class="task-create-form">';
            echo roadqa_csrf_field() . '<input type="hidden" name="action" value="create_work_item">';
            echo '<label class="field"><span>Task title</span><input name="title" maxlength="160" required placeholder="Example: Review tile annotations · batch 12"></label>';
            echo '<label class="field"><span>Assign to</span><select name="tasker_id" required><option value="">Choose tasker</option>';
            foreach ($taskers as $tasker) {
                echo '<option value="' . (int)$tasker['id'] . '">' . roadqa_h($tasker['display_name']) . ' · ' . roadqa_h($tasker['email']) . '</option>';
            }
            echo '</select></label>';
            echo '<label class="field"><span>Sample / external reference</span><input name="external_ref" maxlength="160" placeholder="Sample UUID, dataset item, or project reference"></label>';
            echo '<label class="field field-wide"><span>Instructions</span><textarea name="instructions" maxlength="5000" rows="3" placeholder="Describe the scope and expected annotation deliverable"></textarea></label>';
            echo '<div class="field-wide"><button class="button button-primary" type="submit">Assign work item</button></div></form>';
        }
        echo '</section>';
    }
    $items = roadqa_list_items($db, $user, 200);
    echo '<section class="panel"><div class="panel-heading"><div><h2>' . ($isAdmin ? 'All assignments' : 'Your assignments') . '</h2>';
    echo '<p>' . count($items) . ' work item' . (count($items) === 1 ? '' : 's') . ' · Latest revision and status shown.</p></div></div>';
    roadqa_render_work_table($items, $isAdmin);
    echo '</section>';
}

function roadqa_get_work_item(PDO $db, int $id, array $user): ?array
{
    $sql = 'SELECT w.*, t.display_name AS tasker_name, t.email AS tasker_email,
                   c.display_name AS creator_name
            FROM work_items w JOIN users t ON t.id = w.tasker_id
            JOIN users c ON c.id = w.created_by WHERE w.id = :id';
    $parameters = [':id' => $id];
    if ($user['role'] === 'tasker') {
        $sql .= ' AND w.tasker_id = :tasker_id';
        $parameters[':tasker_id'] = $user['id'];
    }
    $statement = $db->prepare($sql);
    $statement->execute($parameters);
    $item = $statement->fetch();
    return $item ?: null;
}

function roadqa_render_task(PDO $db, array $user, int $id): void
{
    $item = roadqa_get_work_item($db, $id, $user);
    if (!$item) {
        http_response_code(404);
        echo '<div class="alert alert-error">Work item not found.</div>';
        return;
    }
    $isAdmin = $user['role'] === 'admin';
    echo '<div class="page-heading"><div><span class="eyebrow"><a href="index.php?page=tasks">WORK QUEUE</a> / ITEM ' . (int)$item['id'] . '</span>';
    echo '<h1>' . roadqa_h($item['title']) . '</h1><p>' . roadqa_h($item['external_ref'] ?: 'No external reference') . '</p></div>';
    echo roadqa_status_badge((string)$item['status']) . '</div>';
    echo '<div class="detail-grid"><div class="detail-main">';
    echo '<section class="panel"><div class="panel-heading"><div><h2>Assignment details</h2><p>Created by ' . roadqa_h($item['creator_name']) . ' · Updated ' . roadqa_h($item['updated_at']) . '</p></div></div>';
    echo '<div class="detail-content"><p class="detail-label">Instructions</p><div class="instruction-box">' . nl2br(roadqa_h($item['instructions'] ?: 'No additional instructions.')) . '</div>';
    if ($isAdmin) {
        echo '<p class="detail-label">Assigned tasker</p><p>' . roadqa_h($item['tasker_name']) . ' <span class="muted">(' . roadqa_h($item['tasker_email']) . ')</span></p>';
    }
    echo '<p class="detail-label">Submission</p>';
    if ($item['annotation_json']) {
        echo '<pre class="json-view">' . roadqa_h($item['annotation_json']) . '</pre>';
        echo '<p class="muted">Revision ' . (int)$item['revision'] . ' · Submitted ' . roadqa_h((string)$item['submitted_at']) . '</p>';
    } else {
        echo '<div class="empty-inline">No annotation has been submitted yet.</div>';
    }
    echo '</div></section>';

    $reviewsQuery = $db->prepare(
        'SELECT r.*, u.display_name AS reviewer_name FROM work_reviews r
         JOIN users u ON u.id = r.reviewer_id WHERE r.work_item_id = :id ORDER BY r.id DESC'
    );
    $reviewsQuery->execute([':id' => $id]);
    $reviews = $reviewsQuery->fetchAll();
    echo '<section class="panel"><div class="panel-heading"><div><h2>Review history</h2><p>Every review outcome and feedback note is retained.</p></div></div>';
    if (!$reviews) {
        echo '<div class="empty-inline">No review decision has been recorded yet.</div>';
    } else {
        echo '<div class="timeline">';
        foreach ($reviews as $review) {
            echo '<article class="timeline-entry"><div class="timeline-dot"></div><div><div class="timeline-head">';
            echo roadqa_status_badge((string)$review['status']) . '<span>' . roadqa_h($review['reviewer_name']) . ' · ' . roadqa_h($review['created_at']) . '</span></div>';
            echo '<p>' . roadqa_h($review['feedback'] ?: 'No additional feedback.') . '</p></div></article>';
        }
        echo '</div>';
    }
    echo '</section>';

    $revisionsQuery = $db->prepare(
        'SELECT revision, annotation_json, created_at FROM work_revisions
         WHERE work_item_id = :id ORDER BY revision DESC'
    );
    $revisionsQuery->execute([':id' => $id]);
    $revisions = $revisionsQuery->fetchAll();
    echo '<details class="panel history-panel"><summary>Submission versions (' . count($revisions) . ')</summary>';
    if (!$revisions) {
        echo '<p class="muted">No versions yet.</p>';
    }
    foreach ($revisions as $revision) {
        echo '<div class="revision-card"><b>Revision ' . (int)$revision['revision'] . '</b><small>' . roadqa_h($revision['created_at']) . '</small>';
        echo '<pre class="json-view">' . roadqa_h($revision['annotation_json']) . '</pre></div>';
    }
    echo '</details>';

    $reportsQuery = $db->prepare(
        'SELECT id, verdict, created_at FROM qa_reports WHERE work_item_id = :id ORDER BY id DESC'
    );
    $reportsQuery->execute([':id' => $id]);
    $reports = $reportsQuery->fetchAll();
    if ($reports) {
        echo '<section class="panel"><div class="panel-heading"><div><h2>RoadQA inspections</h2><p>Saved reports from the private validation engine.</p></div></div><div class="report-list">';
        foreach ($reports as $report) {
            echo '<a href="index.php?page=report&id=' . (int)$report['id'] . '"><span>Report #' . (int)$report['id'] . '</span>';
            echo '<b>' . roadqa_h((string)$report['verdict']) . '</b><small>' . roadqa_h($report['created_at']) . '</small></a>';
        }
        echo '</div></section>';
    }
    echo '</div><aside class="detail-side">';
    if (!$isAdmin && in_array($item['status'], ['pending', 'corrections_needed'], true)) {
        echo '<section class="panel"><div class="panel-heading"><div><h2>Submit annotation</h2>';
        echo '<p>Submitting creates a new revision and sends the work back for review.</p></div></div>';
        echo '<form method="post" action="index.php?page=task&id=' . $id . '" class="form-stack">';
        echo roadqa_csrf_field() . '<input type="hidden" name="action" value="submit_work">';
        echo '<input type="hidden" name="work_item_id" value="' . $id . '">';
        echo '<label class="field"><span>Annotation JSON</span><textarea name="annotation_json" rows="13" maxlength="2000000" required placeholder=\'{"annotations": []}\'>' . roadqa_h((string)($item['annotation_json'] ?? '')) . '</textarea></label>';
        echo '<p class="form-help">Valid JSON up to 2 MB. The submitted version is preserved in history.</p>';
        echo '<button class="button button-primary button-block" type="submit">Submit for review</button></form></section>';
    }
    if ($isAdmin && $item['annotation_json']) {
        if (in_array($item['status'], ['pending', 'reviewed'], true)) {
            echo '<section class="panel"><div class="panel-heading"><div><h2>Record review</h2><p>Choose an outcome. Corrections and rejection require feedback.</p></div></div>';
            echo '<form method="post" action="index.php?page=task&id=' . $id . '" class="form-stack">';
            echo roadqa_csrf_field() . '<input type="hidden" name="action" value="review_work">';
            echo '<input type="hidden" name="work_item_id" value="' . $id . '">';
            echo '<label class="field"><span>Decision</span><select name="status" required>';
            if ($item['status'] === 'pending') {
                echo '<option value="reviewed">Reviewed · continue review</option>';
            } else {
                echo '<option value="good">Good · approved</option><option value="corrections_needed">Corrections needed</option><option value="rejected">Rejected</option>';
            }
            echo '</select></label>';
            echo '<label class="field"><span>Feedback to tasker</span><textarea name="feedback" rows="5" maxlength="5000" placeholder="Required for corrections or rejection"></textarea></label>';
            echo '<button class="button button-primary button-block" type="submit">Save review decision</button></form></section>';
        }
        echo '<section class="panel"><div class="panel-heading"><div><h2>Run QA checks</h2><p>Use normalized request JSON with an <code>annotations</code> array.</p></div></div>';
        echo '<form method="post" action="index.php?page=task&id=' . $id . '">';
        echo roadqa_csrf_field() . '<input type="hidden" name="action" value="run_qa"><input type="hidden" name="work_item_id" value="' . $id . '">';
        echo '<button class="button button-secondary button-block" type="submit">Validate current submission</button></form>';
        echo '<p class="form-help">The Python QA engine is called server-to-server. Keep its port private on web deployments.</p></section>';
    }
    if (!$isAdmin && in_array($item['status'], ['good', 'rejected'], true)) {
        echo '<section class="panel success-panel"><h2>Review complete</h2><p>This item is ' . roadqa_h(strtolower(roadqa_status_text((string)$item['status']))) . '.</p></section>';
    }
    echo '</aside></div>';
}

function roadqa_render_team(PDO $db): void
{
    $credentials = $_SESSION['new_team_credentials'] ?? null;
    unset($_SESSION['new_team_credentials']);
    echo '<div class="page-heading"><div><span class="eyebrow">TEAM ACCESS</span><h1>Team directory</h1>';
    echo '<p>Create administrator or tasker accounts and provide temporary passwords through a secure channel.</p></div></div>';
    if (is_array($credentials)) {
        echo '<div class="credential-reveal"><strong>Copy this temporary password now</strong>';
        echo '<p>It is shown once. The new ' . roadqa_h((string)$credentials['role']) . ' must change it at first sign-in.</p>';
        echo '<div><code>' . roadqa_h((string)$credentials['email']) . '</code><code>' . roadqa_h((string)$credentials['password']) . '</code></div></div>';
    }
    echo '<div class="team-grid"><section class="panel"><div class="panel-heading"><div><h2>Add a team member</h2>';
    echo '<p>Invite a teammate. New accounts require a password change on first use.</p></div></div>';
    echo '<form method="post" action="index.php?page=team" class="form-stack">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="create_team_member">';
    echo roadqa_form_field('Full name', 'display_name', 'text', '', 'Tasker name', 'required maxlength="100" autocomplete="name"');
    echo roadqa_form_field('Email address', 'email', 'email', '', 'tasker@company.com', 'required maxlength="254" autocomplete="email"');
    echo '<label class="field"><span>Role</span><select name="role"><option value="tasker">Tasker</option><option value="admin">Administrator</option></select></label>';
    echo '<button class="button button-primary button-block" type="submit">Create team account</button></form></section>';
    $taskers = $db->query(
        "SELECT u.id, u.display_name, u.email, u.is_active, u.created_at,
                u.role,
                COUNT(w.id) AS work_count,
                SUM(CASE WHEN w.status = 'corrections_needed' THEN 1 ELSE 0 END) AS correction_count,
                SUM(CASE WHEN w.status = 'good' THEN 1 ELSE 0 END) AS good_count
         FROM users u LEFT JOIN work_items w ON w.tasker_id = u.id
         GROUP BY u.id ORDER BY u.role, u.display_name"
    )->fetchAll();
    echo '<section class="panel"><div class="panel-heading"><div><h2>Team roster</h2><p>' . count($taskers) . ' team account' . (count($taskers) === 1 ? '' : 's') . '</p></div></div>';
    if (!$taskers) {
        echo '<div class="empty-inline">No taskers have been added.</div>';
    } else {
        echo '<div class="table-wrap"><table><thead><tr><th>Team member</th><th>Role</th><th>Work items</th><th>Good</th><th>Corrections</th><th>Access</th></tr></thead><tbody>';
        foreach ($taskers as $tasker) {
            echo '<tr><td><b>' . roadqa_h($tasker['display_name']) . '</b><small>' . roadqa_h($tasker['email']) . '</small></td>';
            echo '<td>' . roadqa_h(ucfirst($tasker['role'])) . '</td>';
            echo '<td>' . (int)$tasker['work_count'] . '</td><td>' . (int)$tasker['good_count'] . '</td>';
            echo '<td>' . (int)$tasker['correction_count'] . '</td><td>' . ((int)$tasker['is_active'] === 1 ? 'Active' : 'Disabled') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section></div>';
}

function roadqa_render_qa(PDO $db): void
{
    echo '<div class="page-heading"><div><span class="eyebrow">VALIDATION</span><h1>Run QA checks</h1>';
    echo '<p>Inspect normalized input, exported labels, or a read-only Segments.ai sample.</p></div></div>';
    $segmentsResult = $_SESSION['segments_result'] ?? null;
    unset($_SESSION['segments_result']);
    if (is_array($segmentsResult) && isset($segmentsResult['result'])) {
        $result = $segmentsResult['result'];
        echo '<section class="panel"><div class="panel-heading"><div><h2>Segments.ai ';
        echo ($segmentsResult['type'] ?? '') === 'schema' ? 'dataset schema' : 'samples';
        echo '</h2><p>Returned by the private Python backend.</p></div></div>';
        if (($segmentsResult['type'] ?? '') === 'schema') {
            echo '<p class="muted">' . (int)($result['category_count'] ?? 0) . ' categories</p><div class="category-grid">';
            foreach (($result['categories'] ?? []) as $category) {
                echo '<div><b>' . roadqa_h((string)($category['name'] ?? '')) . '</b><code>ID ' . roadqa_h((string)($category['id'] ?? '')) . '</code></div>';
            }
            echo '</div>';
        } else {
            echo '<div class="table-wrap"><table><thead><tr><th>Sample</th><th>UUID</th><th></th></tr></thead><tbody>';
            foreach (($result['samples'] ?? []) as $sample) {
                echo '<tr><td>' . roadqa_h((string)($sample['name'] ?? 'Unnamed sample')) . '</td>';
                echo '<td><code>' . roadqa_h((string)($sample['uuid'] ?? '')) . '</code></td>';
                echo '<td><button class="copy-uuid" type="button" data-uuid="' . roadqa_h((string)($sample['uuid'] ?? '')) . '">Select UUID</button></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
    }

    echo '<div class="qa-grid">';
    echo '<section class="panel"><div class="panel-heading"><div><h2>Validate an exported label</h2>';
    echo '<p>The backend resolves category IDs from the optional live dataset schema.</p></div></div>';
    echo '<form method="post" action="index.php?page=qa" enctype="multipart/form-data" class="form-stack">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="upload_label">';
    echo '<label class="field"><span>Label JSON file</span><input type="file" name="label_file" accept=".json,application/json" required></label>';
    echo '<label class="field"><span>Sample context JSON <small>(optional)</small></span><input type="file" name="sample_file" accept=".json,application/json"></label>';
    echo '<label class="field"><span>Dataset identifier <small>(optional)</small></span><input name="dataset" placeholder="owner/dataset"></label>';
    echo '<label class="field"><span>Batch <small>(optional)</small></span><input name="batch" type="number" min="0"></label>';
    echo '<p class="form-help">Maximum file size is 160 MB each. The PHP host must allow large uploads. Source files are not retained by the portal.</p>';
    echo '<button class="button button-primary" type="submit">Upload and validate</button></form></section>';

    echo '<section class="panel"><div class="panel-heading"><div><h2>Segments.ai</h2>';
    echo '<p>Credentials remain in the private Python backend environment.</p></div><span class="role-chip">READ ONLY</span></div>';
    echo '<form method="post" action="index.php?page=qa" class="segments-lookup">';
    echo roadqa_csrf_field() . '<label class="field"><span>Dataset identifier</span><input name="dataset" placeholder="owner/dataset" required></label>';
    echo '<div class="button-row"><button class="button button-secondary" name="action" value="load_segments_schema" type="submit">Load schema</button>';
    echo '<button class="button button-secondary" name="action" value="load_segments_samples" type="submit">List samples</button></div></form>';
    echo '<form method="post" action="index.php?page=qa" class="form-stack segments-validate">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="validate_segments_sample">';
    echo roadqa_form_field('Dataset identifier', 'dataset', 'text', '', 'owner/dataset', 'required');
    echo roadqa_form_field('Sample UUID', 'sample_uuid', 'text', '', 'Paste a sample UUID', 'required');
    echo roadqa_form_field('Label set', 'labelset', 'text', 'ground-truth', 'ground-truth', 'required');
    echo roadqa_form_field('Batch', 'batch', 'number', '', 'Optional', 'min="0"');
    echo '<button class="button button-primary" type="submit">Fetch and validate sample</button></form>';
    echo '<p class="form-help">Set <code>SEGMENTS_API_KEY</code> in the backend process. Never put it in PHP, browser code, or the database.</p></section>';

    echo '<section class="panel qa-panel"><div class="panel-heading"><div><h2>Validate normalized JSON</h2>';
    echo '<p>Request format: <code>{"annotations": [...]}</code>. Report is persisted for admins.</p></div></div>';
    echo '<form method="post" action="index.php?page=qa" class="form-stack">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="run_manual_qa">';
    echo '<label class="field"><span>Normalized annotation request JSON</span><textarea name="annotations_json" rows="18" maxlength="2000000" required spellcheck="false">{"annotations":[]}</textarea></label>';
    echo '<p class="form-help">Maximum input size: 2 MB. Results include incomplete checks and will never report a complete PASS while required modules are missing.</p>';
    echo '<button class="button button-primary" type="submit">Run validation</button></form></section>';
    echo '</div>';

    echo '<section class="panel"><div class="panel-heading"><div><h2>Import an existing report</h2>';
    echo '<p>Imported results are labelled as historical and are not recalculated.</p></div></div>';
    echo '<form method="post" action="index.php?page=qa" enctype="multipart/form-data" class="inline-upload-form">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="import_report">';
    echo '<input type="file" name="report_file" accept=".json,application/json" required>';
    echo '<button class="button button-secondary" type="submit">Import report JSON</button></form></section>';

    echo '<section class="panel"><div class="panel-heading"><div><h2>Correction audit</h2>';
    echo '<p>Record a proposed change and its reason. Approval records a decision only; no source annotation is modified.</p></div></div>';
    echo '<p><a class="button button-secondary" href="index.php?page=export-corrections">Export approved proposals (JSON)</a></p>';
    echo '<div class="notice notice-warning">Copy the exact original object and enter the proposed object as JSON. Both versions and the acting admin are retained in the audit history.</div>';
    echo '<form method="post" action="index.php?page=qa" class="task-create-form">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="propose_correction">';
    echo '<label class="field"><span>Original JSON object</span><textarea name="original_json" rows="8" maxlength="1000000" required spellcheck="false" placeholder=\'{"field":"current value"}\'></textarea></label>';
    echo '<label class="field"><span>Proposed JSON object</span><textarea name="proposed_json" rows="8" maxlength="1000000" required spellcheck="false" placeholder=\'{"field":"proposed value"}\'></textarea></label>';
    echo '<label class="field"><span>Related work item ID <small>(optional)</small></span><input name="work_item_id" type="number" min="1"></label>';
    echo '<label class="field"><span>Related QA report ID <small>(optional)</small></span><input name="qa_report_id" type="number" min="1"></label>';
    echo '<label class="field field-wide"><span>Reason for correction</span><textarea name="reason" rows="3" maxlength="5000" required></textarea></label>';
    echo '<div class="field-wide"><button class="button button-primary" type="submit">Save audit-only proposal</button></div></form>';
    $correctionQuery = $db->query(
        'SELECT id, work_item_id, qa_report_id, original_json, proposed_json, reason, status,
                created_by_label, reviewed_by_label, decision_feedback, created_at, reviewed_at
         FROM correction_proposals ORDER BY id DESC LIMIT 50'
    );
    $proposals = $correctionQuery->fetchAll();
    if (!$proposals) {
        echo '<div class="empty-inline">No correction proposals have been recorded.</div>';
    } else {
        echo '<div class="report-list">';
        foreach ($proposals as $proposal) {
            $proposalId = (int)$proposal['id'];
            $status = (string)$proposal['status'];
            echo '<details class="revision-card"><summary><b>Proposal #' . $proposalId . '</b> · ';
            echo roadqa_h(ucfirst($status)) . '</summary><p>' . roadqa_h($proposal['reason']) . '</p>';
            echo '<p class="muted">Created ' . roadqa_h($proposal['created_at']) . ' · Proposed by ';
            echo roadqa_h($proposal['created_by_label']) . '</p>';
            if ($proposal['work_item_id'] !== null) {
                echo '<p><a class="text-link" href="index.php?page=task&id=' . (int)$proposal['work_item_id'] . '">Related work item #' . (int)$proposal['work_item_id'] . '</a></p>';
            }
            if ($proposal['qa_report_id'] !== null) {
                echo '<p><a class="text-link" href="index.php?page=report&id=' . (int)$proposal['qa_report_id'] . '">Related QA report #' . (int)$proposal['qa_report_id'] . '</a></p>';
            }
            if ($proposal['reviewed_by_label'] !== null) {
                echo '<p class="muted">Decision by ' . roadqa_h($proposal['reviewed_by_label']) . ' · ';
                echo roadqa_h((string)$proposal['reviewed_at']) . '</p>';
            }
            if ($proposal['decision_feedback'] !== '') {
                echo '<p>Decision note: ' . roadqa_h($proposal['decision_feedback']) . '</p>';
            }
            echo '<div class="task-create-form"><div><p class="detail-label">Original (unchanged)</p><pre class="json-view">';
            echo roadqa_h($proposal['original_json']);
            echo '</pre></div><div><p class="detail-label">Proposed</p><pre class="json-view">';
            echo roadqa_h($proposal['proposed_json']);
            echo '</pre></div></div>';
            if ($status === 'pending') {
                echo '<div class="button-row"><form method="post" action="index.php?page=qa">';
                echo roadqa_csrf_field() . '<input type="hidden" name="action" value="approve_correction">';
                echo '<input type="hidden" name="proposal_id" value="' . $proposalId . '">';
                echo '<button class="button button-secondary" type="submit">Approve (audit only)</button></form>';
                echo '<form method="post" action="index.php?page=qa" class="form-stack">';
                echo roadqa_csrf_field() . '<input type="hidden" name="action" value="reject_correction">';
                echo '<input type="hidden" name="proposal_id" value="' . $proposalId . '">';
                echo '<label class="field"><span>Rejection reason</span><input name="decision_feedback" maxlength="5000" required></label>';
                echo '<button class="button button-secondary" type="submit">Reject proposal</button></form></div>';
            }
            echo '</details>';
        }
        echo '</div>';
    }
    echo '</section>';

    $rows = $db->query(
        'SELECT id, verdict, source_type, source_label, created_at FROM qa_reports ORDER BY id DESC LIMIT 20'
    )->fetchAll();
    echo '<section class="panel"><div class="panel-heading"><div><h2>Recent reports</h2><p>QA results retained in the portal database.</p></div></div>';
    if (!$rows) {
        echo '<div class="empty-inline">No reports yet.</div>';
    } else {
        echo '<div class="report-list">';
        foreach ($rows as $row) {
            echo '<a href="index.php?page=report&id=' . (int)$row['id'] . '"><span>Report #' . (int)$row['id'] . '</span>';
            echo '<b>' . roadqa_h($row['verdict']) . '</b><small>' . roadqa_h($row['source_type'] . ' · ' . $row['source_label'] . ' · ' . $row['created_at']) . '</small></a>';
        }
        echo '</div>';
    }
    echo '</section>';
}

function roadqa_render_report(PDO $db, int $id): void
{
    $report = roadqa_get_report($db, $id);
    if (!$report) {
        http_response_code(404);
        echo '<div class="alert alert-error">QA report not found.</div>';
        return;
    }
    $payload = $report['report'];
    $verdict = strtoupper((string)$report['verdict']) === 'FAILED' ? 'FAIL' : (string)$report['verdict'];
    echo '<div class="page-heading"><div><span class="eyebrow">SAVED QA REPORT · #' . (int)$report['id'] . '</span>';
    echo '<h1>' . roadqa_h($verdict) . '</h1>';
    echo '<p>Created by ' . roadqa_h($report['created_by_name']) . ' · ' . roadqa_h($report['created_at']) . ' · ';
    echo roadqa_h($report['source_type'] . ' · ' . $report['source_label']) . '</p></div>';
    echo '<div class="button-row"><a class="button button-secondary" href="index.php?page=export-report&id=' . (int)$report['id'] . '">Export JSON</a>';
    echo '<a class="button button-secondary" href="index.php?page=export-report&id=' . (int)$report['id'] . '&format=csv">Export CSV</a>';
    echo '<a class="button button-secondary" href="index.php?page=qa">Back to QA</a></div></div>';
    if ($report['source_type'] === 'imported_legacy') {
        echo '<div class="notice notice-warning"><b>Imported historical report.</b> This report is displayed as recorded and was not recalculated. Treat its schema and rule assumptions as unverified unless independently confirmed.</div>';
    }
    echo '<div class="metric-grid report-metrics"><article class="metric-card"><span class="metric-label">ANNOTATIONS</span><strong>' . (int)($payload['annotations_checked'] ?? 0) . '</strong></article>';
    $counts = $payload['counts_by_status'] ?? [];
    $reviewCount = (int)($counts['needs_review'] ?? 0) + (int)($counts['unverified'] ?? 0);
    echo '<article class="metric-card"><span class="metric-label">FAILED</span><strong>' . (int)($counts['failed'] ?? 0) . '</strong></article>';
    echo '<article class="metric-card"><span class="metric-label">NEEDS REVIEW</span><strong>' . $reviewCount . '</strong></article>';
    echo '<article class="metric-card"><span class="metric-label">NOT IMPLEMENTED</span><strong>' . count($payload['checks_not_implemented'] ?? []) . '</strong></article></div>';
    if (!empty($payload['checks_not_implemented'])) {
        echo '<section class="panel"><div class="panel-heading"><div><h2>Incomplete checks</h2><p>These modules were not performed; the report is not a full pass.</p></div></div><ul class="incomplete-list">';
        foreach ($payload['checks_not_implemented'] as $module) {
            echo '<li>' . roadqa_h((string)$module) . '</li>';
        }
        echo '</ul></section>';
    }
    echo '<section class="panel"><div class="panel-heading"><div><h2>Findings</h2><p>' . count($payload['findings'] ?? []) . ' results · Schema: ' . roadqa_h((string)($payload['dataset_schema_status'] ?? 'not recorded')) . '</p></div></div>';
    $findings = $payload['findings'] ?? [];
    if (!$findings) {
        echo '<div class="empty-inline">No findings were returned. Incomplete checks are listed above.</div>';
    } else {
        echo '<div class="table-wrap"><table><thead><tr><th>Status</th><th>Rule</th><th>Annotation</th><th>Category</th><th>Finding</th></tr></thead><tbody>';
        foreach ($findings as $finding) {
            $status = (string)($finding['status'] ?? '');
            echo '<tr><td><span class="status status-' . roadqa_h($status) . '">' . roadqa_h(strtoupper(str_replace('_', ' ', $status))) . '</span></td>';
            echo '<td>' . roadqa_h((string)($finding['rule_id'] ?? '')) . '</td>';
            echo '<td>' . roadqa_h((string)($finding['annotation_id'] ?? '')) . '</td>';
            echo '<td>' . roadqa_h((string)($finding['category'] ?? '')) . '</td>';
            echo '<td>' . roadqa_h((string)($finding['message'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
}

function roadqa_render_change_password(): void
{
    echo '<div class="page-heading"><div><span class="eyebrow">ACCOUNT SECURITY</span><h1>Change your password</h1>';
    echo '<p>Choose a new password before continuing to the workspace.</p></div></div>';
    echo '<section class="panel narrow-panel"><form method="post" action="index.php?page=change-password" class="form-stack">';
    echo roadqa_csrf_field() . '<input type="hidden" name="action" value="change_password">';
    echo roadqa_form_field('Current password', 'current_password', 'password', '', 'Temporary or current password', 'required autocomplete="current-password"');
    echo roadqa_form_field('New password', 'password', 'password', '', 'At least 6 characters', 'required minlength="6" autocomplete="new-password"');
    echo roadqa_form_field('Confirm new password', 'password_confirmation', 'password', '', 'Repeat new password', 'required minlength="6" autocomplete="new-password"');
    echo '<button class="button button-primary" type="submit">Update password</button></form></section>';
}

function roadqa_render_page(PDO $db, string $page, ?array $user, ?array $flash, ?string $error): void
{
    if (!$user) {
        roadqa_render_auth($db, $page === 'setup' ? 'setup' : 'login', $flash, $error);
        return;
    }
    $titles = [
        'dashboard' => 'Overview',
        'tasks' => 'Work queue',
        'task' => 'Work item',
        'team' => 'Team',
        'qa' => 'QA validation',
        'report' => 'Saved report',
        'change-password' => 'Change password',
    ];
    roadqa_page_start($titles[$page] ?? 'Overview', $page, $user);
    roadqa_render_flash($flash, $error);
    if ($page === 'change-password') {
        roadqa_render_change_password();
    } elseif ($user['must_change_password']) {
        echo '<div class="alert alert-info">Change your temporary password to continue.</div>';
        roadqa_render_change_password();
    } elseif ($page === 'dashboard') {
        roadqa_render_dashboard($db, $user);
    } elseif ($page === 'tasks') {
        roadqa_render_tasks($db, $user);
    } elseif ($page === 'task') {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            http_response_code(404);
            echo '<div class="alert alert-error">Work item not found.</div>';
        } else {
            roadqa_render_task($db, $user, $id);
        }
    } elseif ($page === 'team' && $user['role'] === 'admin') {
        roadqa_render_team($db);
    } elseif ($page === 'qa' && $user['role'] === 'admin') {
        roadqa_render_qa($db);
    } elseif ($page === 'report' && $user['role'] === 'admin') {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            http_response_code(404);
            echo '<div class="alert alert-error">QA report not found.</div>';
        } else {
            roadqa_render_report($db, $id);
        }
    } elseif ($page === 'team' || $page === 'qa' || $page === 'report') {
        http_response_code(403);
        echo '<div class="alert alert-error">Administrator access is required.</div>';
    } else {
        roadqa_render_dashboard($db, $user);
    }
    roadqa_page_end();
}
