<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

if (
    !isset($_SESSION['user_type']) ||
    $_SESSION['user_type'] !== 'hod' ||
    !isset($_SESSION['hod_logged_in'])
) {
    header("Location: login.php");
    exit();
}

function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function db_table_exists($conn, $table) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->bind_param("s", $table);
    $stmt->execute();
    return intval($stmt->get_result()->fetch_assoc()['total'] ?? 0) > 0;
}

function db_column_exists($conn, $table, $column) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    return intval($stmt->get_result()->fetch_assoc()['total'] ?? 0) > 0;
}

function ensure_hod_dashboard_tables($conn) {
    $conn->query("
        CREATE TABLE IF NOT EXISTS lecturer_missing_mark_remarks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            lecturer_id INT NULL,
            author VARCHAR(150) NOT NULL,
            remark TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_request_id (request_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS status_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            actor_type VARCHAR(30) NOT NULL,
            actor_id INT NULL,
            actor_name VARCHAR(150) NOT NULL,
            old_status VARCHAR(50) NULL,
            new_status VARCHAR(50) NOT NULL,
            notes TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_request_id (request_id),
            INDEX idx_actor (actor_type, actor_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        ALTER TABLE missing_marks_requests
        MODIFY status ENUM('pending','under review','approved','rejected','escalated') DEFAULT 'pending'
    ");
}

ensure_hod_dashboard_tables($conn);

$hod_id = intval($_SESSION['hod_id'] ?? 0);
$hod_name = $_SESSION['hod_name'] ?? 'HoD';
$hod_email = $_SESSION['hod_email'] ?? '';
$hod_dept_id = intval($_SESSION['hod_dept_id'] ?? 0);
$hod_dept_name = $_SESSION['hod_dept_name'] ?? 'Assigned Department';
$active_page = $_GET['page'] ?? 'dashboard';
$allowed_pages = ['dashboard', 'requests', 'notifications', 'lecturers', 'profile'];
if (!in_array($active_page, $allowed_pages, true)) {
    $active_page = 'dashboard';
}
$search_query = trim($_GET['q'] ?? '');
$flash = $_SESSION['hod_dashboard_flash'] ?? '';
unset($_SESSION['hod_dashboard_flash']);

$facilitator_table = null;
foreach (['course_facilitators', 'course_facilitors'] as $candidate_table) {
    if (db_table_exists($conn, $candidate_table)) {
        $facilitator_table = $candidate_table;
        break;
    }
}

$fac_join = "
    LEFT JOIN (
        SELECT '' AS clean_module_code, 'Not assigned' AS facilitator_name, '' AS facilitator_email
    ) cf ON 1 = 0
";
$fac_list_sql = "";
if ($facilitator_table) {
    $has_module_column = db_column_exists($conn, $facilitator_table, 'module_code');
    $has_sem_column = db_column_exists($conn, $facilitator_table, 'sem_code');
    if ($has_module_column && $has_sem_column) {
        $fac_unit_expr = "COALESCE(NULLIF(TRIM(module_code), ''), NULLIF(TRIM(sem_code), ''))";
    } elseif ($has_module_column) {
        $fac_unit_expr = "TRIM(module_code)";
    } elseif ($has_sem_column) {
        $fac_unit_expr = "TRIM(sem_code)";
    } else {
        $fac_unit_expr = "''";
    }
    $fac_unit_key_sql = "REPLACE($fac_unit_expr, ' ', '')";
    $fac_join = "
        LEFT JOIN (
            SELECT
                $fac_unit_key_sql AS clean_module_code,
                MIN(facilitator_name) AS facilitator_name,
                MIN(facilitator_email) AS facilitator_email
            FROM `$facilitator_table`
            GROUP BY $fac_unit_key_sql
        ) cf ON cf.clean_module_code = REPLACE(mmr.unit_code, ' ', '')
    ";
    $fac_list_sql = "
        SELECT
            MIN(cf.facilitator_name) AS facilitator_name,
            MIN(cf.facilitator_email) AS facilitator_email,
            COUNT(DISTINCT pm.code) AS unit_count
        FROM `$facilitator_table` cf
        INNER JOIN programme_module pm
            ON REPLACE(pm.code, ' ', '') = REPLACE($fac_unit_expr, ' ', '')
        WHERE pm.dept_id = ?
        GROUP BY cf.facilitator_email, cf.facilitator_name
        ORDER BY cf.facilitator_name
    ";
}

$base_sql = "
    SELECT
        mmr.*,
        COALESCE(sn.name, mmr.admission_no) AS student_name,
        COALESCE(sem.description, mmr.semester) AS semester_description,
        COALESCE(cf.facilitator_name, 'Not assigned') AS lecturer_name,
        COALESCE(cf.facilitator_email, '') AS lecturer_email
    FROM missing_marks_requests mmr
    LEFT JOIN student_new sn ON sn.admission_no = mmr.admission_no
    LEFT JOIN semester sem ON sem.start_date = mmr.semester
    $fac_join
    WHERE (
        mmr.dept_id = ?
        OR EXISTS (
            SELECT 1
            FROM programme_module pm_scope
            WHERE REPLACE(pm_scope.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
              AND pm_scope.dept_id = ?
        )
    )
    ORDER BY FIELD(LOWER(mmr.status), 'escalated', 'pending', 'under review', 'approved', 'rejected'), mmr.created_at DESC
";
$req_stmt = $conn->prepare($base_sql);
$req_stmt->bind_param("ii", $hod_dept_id, $hod_dept_id);
$req_stmt->execute();
$req_res = $req_stmt->get_result();
$requests = [];
while ($row = $req_res->fetch_assoc()) {
    $requests[] = $row;
}

$remarks_by_request = [];
if (!empty($requests)) {
    $ids = array_map(function($row) { return intval($row['id']); }, $requests);
    $id_list = implode(',', $ids);
    $remark_res = $conn->query("SELECT * FROM lecturer_missing_mark_remarks WHERE request_id IN ($id_list) ORDER BY created_at ASC");
    while ($remark = $remark_res->fetch_assoc()) {
        $remarks_by_request[intval($remark['request_id'])][] = $remark;
    }
}

$stats = ['total' => count($requests), 'pending' => 0, 'review' => 0, 'resolved' => 0, 'escalated' => 0, 'rejected' => 0, 'overdue' => 0];
foreach ($requests as $row) {
    $status = strtolower(trim($row['status'] ?? 'pending'));
    if ($status === 'pending') $stats['pending']++;
    if ($status === 'under review') $stats['review']++;
    if ($status === 'approved' || $status === 'resolved') $stats['resolved']++;
    if ($status === 'escalated') $stats['escalated']++;
    if ($status === 'rejected') $stats['rejected']++;
    $created = strtotime($row['created_at'] ?? '');
    if ($created && $status !== 'approved' && (time() - $created) >= (14 * 24 * 60 * 60)) {
        $stats['overdue']++;
    }
}

$filtered_requests = $requests;
if ($search_query !== '') {
    $needle = strtolower($search_query);
    $filtered_requests = array_values(array_filter($requests, function($row) use ($needle) {
        return strpos(strtolower($row['admission_no'] ?? ''), $needle) !== false
            || strpos(strtolower($row['student_name'] ?? ''), $needle) !== false
            || strpos(strtolower($row['unit_code'] ?? ''), $needle) !== false
            || strpos(strtolower($row['lecturer_name'] ?? ''), $needle) !== false;
    }));
}

$lecturers = [];
if ($fac_list_sql) {
    $lect_stmt = $conn->prepare($fac_list_sql);
    $lect_stmt->bind_param("i", $hod_dept_id);
    $lect_stmt->execute();
    $lect_res = $lect_stmt->get_result();
    while ($lect = $lect_res->fetch_assoc()) {
        $lecturers[] = $lect;
    }
}

$logs = [];
$log_sql = "
    SELECT sl.*, mmr.admission_no, mmr.unit_code
    FROM status_logs sl
    INNER JOIN missing_marks_requests mmr ON mmr.id = sl.request_id
    WHERE sl.actor_type = 'hod'
      AND (
          mmr.dept_id = ?
          OR EXISTS (
              SELECT 1
              FROM programme_module pm_scope
              WHERE REPLACE(pm_scope.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
                AND pm_scope.dept_id = ?
          )
      )
    ORDER BY sl.created_at DESC
    LIMIT 12
";
$log_stmt = $conn->prepare($log_sql);
$log_stmt->bind_param("ii", $hod_dept_id, $hod_dept_id);
$log_stmt->execute();
$log_res = $log_stmt->get_result();
while ($log = $log_res->fetch_assoc()) {
    $logs[] = $log;
}

$notifications = array_values(array_filter($requests, function($row) {
    $status = strtolower($row['status'] ?? 'pending');
    $created = strtotime($row['created_at'] ?? '');
    return $status === 'escalated'
        || !empty($row['student_attended_notice_at'])
        || ($created && $status !== 'approved' && (time() - $created) >= (72 * 60 * 60));
}));

$hour = intval(date('G'));
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>HoD Dashboard</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{--blue:#0ea5d9;--blue-dark:#0284c7;--gold:#e5941a;--green:#16a34a;--red:#ef4444;--ink:#111827;--muted:#64748b;--line:#e2e8f0;--shell:#f5f7fa;--nav:#0f172a}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:var(--shell);color:var(--ink);font-family:Inter,Arial,sans-serif}
.app{display:flex;min-height:100vh}
.sidebar{position:fixed;inset:0 auto 0 0;width:270px;background:var(--nav);color:#fff;display:flex;flex-direction:column;box-shadow:4px 0 18px rgba(15,23,42,.18);z-index:20}
.brand{padding:24px 20px 18px;border-bottom:1px solid rgba(255,255,255,.09)}
.brand img{width:58px;height:58px;border-radius:50%;background:#fff;padding:3px;margin-bottom:10px}
.brand h1{font-size:18px;margin:0 0 3px;font-weight:800}.brand p{margin:0;color:#94a3b8;font-size:12px;font-weight:700}
.scope{margin:14px 14px 10px;padding:12px 14px;border:1px solid rgba(255,255,255,.09);border-radius:8px;background:rgba(255,255,255,.06);font-size:12px;line-height:1.45;color:#cbd5e1}
.nav{display:flex;flex-direction:column;gap:5px;padding:10px 10px;flex:1}
.nav a{display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:8px;color:#cbd5e1;text-decoration:none;font-size:14px;font-weight:800}
.nav a.active,.nav a:hover{background:#1e293b;color:#60a5fa}.nav i{width:19px;text-align:center}
.nav a.logout-link{color:#cbd5e1}
.nav a.logout-link:hover{background:#1e293b;color:#60a5fa}
.side-foot{padding:16px 18px;border-top:1px solid rgba(255,255,255,.09);font-size:11px;color:#94a3b8;text-align:center}
.main{margin-left:270px;min-height:100vh;width:calc(100% - 270px)}
.topbar{height:86px;background:#fff;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 32px}
.welcome h2{margin:0 0 6px;font-size:26px;font-weight:800}.welcome p{margin:0;color:var(--muted);font-size:13px;font-weight:700}
.profile{display:flex;align-items:center;gap:14px}.avatar{width:46px;height:46px;border-radius:50%;display:grid;place-items:center;background:var(--blue);color:#fff;font-weight:800}
.content{padding:26px 34px 44px}.flash{margin-bottom:18px;padding:13px 15px;border-radius:8px;background:#ecfdf5;color:#047857;border:1px solid #bbf7d0;font-size:14px;font-weight:800}
.stats{display:grid;grid-template-columns:repeat(6,minmax(130px,1fr));gap:14px;margin-bottom:24px}
.stat{position:relative;background:#fff;border:1px solid var(--line);border-radius:10px;padding:18px;min-height:116px;box-shadow:0 2px 8px rgba(15,23,42,.05)}
.stat h3{margin:0 40px 14px 0;color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:.04em}.stat strong{font-size:30px}.stat i{position:absolute;right:16px;top:16px;width:38px;height:38px;border-radius:9px;display:grid;place-items:center;color:#fff}
.panel{background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:0 2px 8px rgba(15,23,42,.05);overflow:hidden;margin-bottom:22px}
.panel-head{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;padding:20px 22px;border-bottom:1px solid #edf2f7}
.panel-head h2{margin:0 0 6px;font-size:20px}.panel-head p{margin:0;color:var(--muted);font-size:13px;line-height:1.5}
.search{position:relative;width:min(410px,100%)}.search input{width:100%;height:40px;border:1px solid #dbe3ec;border-radius:8px;padding:0 12px 0 38px;background:#f8fafc;outline:none}.search i{position:absolute;left:13px;top:12px;color:#94a3b8}
.grid-two{display:grid;grid-template-columns:1.5fr .9fr;gap:22px}.queue{padding:16px;display:grid;gap:14px}
.card{border:1px solid #e8edf4;border-radius:10px;overflow:hidden;background:#fff}.card-main{display:grid;grid-template-columns:minmax(0,1fr) 260px;gap:14px;padding:15px}
.fields{background:#f8fafc;border-radius:8px;padding:13px;display:grid;gap:12px}.row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.field span{display:block;font-size:10px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;font-weight:800;margin-bottom:5px}.field strong{font-size:13px;color:#334155}
.status{display:inline-flex;border-radius:999px;padding:5px 10px;font-size:11px;font-weight:800;text-transform:capitalize;border:1px solid #fed7aa;background:#fff7ed;color:#c2410c}
.status.approved{background:#ecfdf5;color:#047857;border-color:#bbf7d0}.status.escalated{background:#fef2f2;color:#b91c1c;border-color:#fecaca}.status.under-review{background:#e0f2fe;color:#0369a1;border-color:#bae6fd}.status.rejected{background:#f1f5f9;color:#475569;border-color:#cbd5e1}
.actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;padding-top:12px;border-top:1px solid #e2e8f0}
.btn{border:0;border-radius:7px;padding:9px 11px;font-size:12px;font-weight:800;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:7px;min-height:36px}.btn.blue{background:var(--blue);color:#fff}.btn.green{background:var(--green);color:#fff}.btn.red{background:#fee2e2;color:#b91c1c}.btn.light{background:#f8fafc;color:#334155;border:1px solid #dbe3ec}.btn.gold{background:var(--gold);color:#fff}
.meta-box{border:1px solid #e2e8f0;border-radius:8px;overflow:hidden}.meta-box table{width:100%;border-collapse:collapse}th{background:#f8fafc;color:#64748b;text-align:left;font-size:10px;text-transform:uppercase;letter-spacing:.05em;padding:10px;font-weight:800}td{padding:11px 10px;border-top:1px solid #f1f5f9;font-size:12px;color:#475569;vertical-align:top}
.review{display:none;background:#f8fafc;border-top:1px solid #edf2f7;padding:14px}.card.open .review{display:block}textarea{width:100%;min-height:82px;border:1px solid #dbe3ec;border-radius:8px;padding:11px;font-family:inherit;resize:vertical}
.empty{min-height:92px;border:1px dashed #e2e8f0;border-radius:9px;display:grid;place-items:center;text-align:center;color:#94a3b8;background:#fbfcfe;padding:18px}
.feed{padding:6px 20px}.feed-item{display:flex;justify-content:space-between;gap:16px;padding:14px 0;border-bottom:1px solid #edf2f7}.feed-item:last-child{border-bottom:0}
@media(max-width:1180px){.stats{grid-template-columns:repeat(3,1fr)}.grid-two,.card-main{grid-template-columns:1fr}}
@media(max-width:760px){.sidebar{position:relative;width:100%;min-height:auto}.app{display:block}.main{margin-left:0;width:100%}.topbar{height:auto;align-items:flex-start;flex-direction:column;padding:18px}.content{padding:18px}.stats{grid-template-columns:1fr}.panel-head{display:block}.search{margin-top:12px}.row{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="app">
    <aside class="sidebar">
        <div class="brand">
            <img src="images/logo.jpg" alt="Maseno University">
            <h1>Maseno University</h1>
            <p>HoD Missing Marks Center</p>
        </div>
        <div class="scope">
            <strong>Department Scope</strong><br>
            <?= h($hod_dept_name) ?>
        </div>
        <nav class="nav">
            <a href="hod_dashboard.php" class="<?= $active_page === 'dashboard' ? 'active' : '' ?>"><i class="fa-solid fa-table-cells-large"></i>Dashboard</a>
            <a href="hod_dashboard.php?page=requests" class="<?= $active_page === 'requests' ? 'active' : '' ?>"><i class="fa-solid fa-list-check"></i>Missing Marks</a>
            <a href="hod_dashboard.php?page=notifications" class="<?= $active_page === 'notifications' ? 'active' : '' ?>"><i class="fa-regular fa-bell"></i>Notifications</a>
            <a href="hod_dashboard.php?page=lecturers" class="<?= $active_page === 'lecturers' ? 'active' : '' ?>"><i class="fa-solid fa-chalkboard-user"></i>Lecturers Action</a>
            <a href="hod_dashboard.php?page=profile" class="<?= $active_page === 'profile' ? 'active' : '' ?>"><i class="fa-regular fa-user"></i>Profile</a>
            <a href="logout.php" class="logout-link"><i class="fa-solid fa-arrow-right-from-bracket"></i>Logout</a>
        </nav>
        <div class="side-foot">&copy; <?= date('Y') ?> Maseno University</div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div class="welcome">
                <h2><?= h($greeting) ?>, <?= h($hod_name) ?>.</h2>
                <p><?= date('l, d F Y H:i') ?> | HoD dashboard</p>
            </div>
            <div class="profile">
                <div style="text-align:right">
                    <strong><?= h($hod_name) ?></strong><br>
                    <span style="color:#64748b;font-size:12px;font-weight:700"><?= h($hod_email ?: 'HoD session') ?></span>
                </div>
                <div class="avatar"><?= h(strtoupper(substr($hod_name, 0, 1))) ?></div>
            </div>
        </header>

        <section class="content">
            <?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>

            <?php if ($active_page === 'dashboard'): ?>
                <div class="stats">
                    <div class="stat"><h3>Total Requests</h3><strong><?= $stats['total'] ?></strong><i style="background:var(--blue)" class="fa-solid fa-inbox"></i></div>
                    <div class="stat"><h3>Pending</h3><strong><?= $stats['pending'] ?></strong><i style="background:var(--gold)" class="fa-regular fa-clock"></i></div>
                    <div class="stat"><h3>Under Review</h3><strong><?= $stats['review'] ?></strong><i style="background:var(--blue-dark)" class="fa-solid fa-magnifying-glass"></i></div>
                    <div class="stat"><h3>Resolved</h3><strong><?= $stats['resolved'] ?></strong><i style="background:var(--green)" class="fa-regular fa-circle-check"></i></div>
                    <div class="stat"><h3>Escalated</h3><strong><?= $stats['escalated'] ?></strong><i style="background:var(--red)" class="fa-solid fa-triangle-exclamation"></i></div>
                    <div class="stat"><h3>Over 14 Days</h3><strong><?= $stats['overdue'] ?></strong><i style="background:#475569" class="fa-solid fa-hourglass-half"></i></div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'dashboard'): ?>
                <div class="grid-two">
                    <div class="panel">
                        <div class="panel-head">
                            <div>
                                <h2>Pending Escalations</h2>
                                <p>Requests still open after 14 days in your department.</p>
                            </div>
                        </div>
                        <div class="feed">
                            <?php $overdue_items = array_slice(array_filter($requests, function($row) {
                                $created = strtotime($row['created_at'] ?? '');
                                return $created && strtolower($row['status'] ?? '') !== 'approved' && (time() - $created) >= (14 * 24 * 60 * 60);
                            }), 0, 6); ?>
                            <?php if (empty($overdue_items)): ?>
                                <div class="empty">No pending escalations over 14 days.</div>
                            <?php else: ?>
                                <?php foreach ($overdue_items as $row): ?>
                                    <div class="feed-item">
                                        <div>
                                            <strong><?= h($row['student_name']) ?></strong>
                                            <div style="color:#64748b;font-size:13px;margin-top:4px"><?= h($row['admission_no']) ?> | <?= h($row['unit_code']) ?> | <?= h($row['lecturer_name']) ?></div>
                                        </div>
                                        <span class="status <?= h(str_replace(' ', '-', strtolower($row['status']))) ?>"><?= h($row['status']) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head">
                            <div>
                                <h2>Recent HoD Actions</h2>
                                <p>Status changes written to status_logs.</p>
                            </div>
                        </div>
                        <div class="feed">
                            <?php if (empty($logs)): ?>
                                <div class="empty">No HoD status actions logged yet.</div>
                            <?php else: ?>
                                <?php foreach (array_slice($logs, 0, 5) as $log): ?>
                                    <div class="feed-item">
                                        <div>
                                            <strong><?= h($log['unit_code']) ?></strong>
                                            <div style="color:#64748b;font-size:13px;margin-top:4px"><?= h($log['old_status'] ?: 'none') ?> to <?= h($log['new_status']) ?></div>
                                        </div>
                                        <span style="color:#64748b;font-size:12px;font-weight:700"><?= h(date('M d H:i', strtotime($log['created_at']))) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'dashboard' || $active_page === 'requests'): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Missing Marks Department Queue</h2>
                            <p>Student notifications, lecturer assignments, and HoD action options for <?= h($hod_dept_name) ?>.</p>
                        </div>
                        <form class="search" method="get">
                            <?php if ($active_page !== 'dashboard'): ?><input type="hidden" name="page" value="<?= h($active_page) ?>"><?php endif; ?>
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="search" name="q" value="<?= h($search_query) ?>" placeholder="Search student, unit, lecturer">
                        </form>
                    </div>
                    <div class="queue">
                        <?php if (empty($filtered_requests)): ?>
                            <div class="empty">No missing mark requests found for this HoD department.</div>
                        <?php else: ?>
                            <?php foreach ($filtered_requests as $row):
                                $request_id = intval($row['id']);
                                $status_key = strtolower(trim($row['status'] ?? 'pending'));
                                $status_class = str_replace(' ', '-', $status_key);
                                $created = !empty($row['created_at']) ? date('M d, Y', strtotime($row['created_at'])) : 'N/A';
                            ?>
                                <article class="card" id="request-<?= $request_id ?>">
                                    <div class="card-main">
                                        <div>
                                            <div class="fields">
                                                <div class="row">
                                                    <div class="field"><span>Student</span><strong><?= h($row['student_name']) ?></strong></div>
                                                    <div class="field"><span>Status</span><strong><span class="status <?= h($status_class) ?>"><?= h($status_key === 'approved' ? 'resolved' : $status_key) ?></span></strong></div>
                                                </div>
                                                <div class="row">
                                                    <div class="field"><span>Reg No</span><strong><?= h($row['admission_no']) ?></strong></div>
                                                    <div class="field"><span>Unit</span><strong><?= h($row['unit_code']) ?> - <?= h($row['unit_name']) ?></strong></div>
                                                </div>
                                                <div class="row">
                                                    <div class="field"><span>Lecturer</span><strong><?= h($row['lecturer_name']) ?></strong></div>
                                                    <div class="field"><span>Submitted</span><strong><?= h($created) ?></strong></div>
                                                </div>
                                                <div class="field"><span>Reason</span><strong><?= h($row['reason'] ?: 'No reason supplied') ?></strong></div>
                                            </div>
                                            <div class="actions">
                                                <form method="post" action="missing%20marks/hod_mark_action.php">
                                                    <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                    <input type="hidden" name="action_type" value="under_review">
                                                    <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                    <button class="btn light" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Review</button>
                                                </form>
                                                <button class="btn light" type="button" data-toggle-review="<?= $request_id ?>"><i class="fa-regular fa-comment-dots"></i> Remark</button>
                                                <form method="post" action="missing%20marks/hod_mark_action.php">
                                                    <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                    <input type="hidden" name="action_type" value="mark_resolved">
                                                    <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                    <button class="btn green" type="submit"><i class="fa-solid fa-check"></i> Resolve</button>
                                                </form>
                                                <form method="post" action="missing%20marks/hod_mark_action.php">
                                                    <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                    <input type="hidden" name="action_type" value="escalate">
                                                    <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                    <button class="btn gold" type="submit"><i class="fa-solid fa-triangle-exclamation"></i> Escalate</button>
                                                </form>
                                                <form method="post" action="missing%20marks/hod_mark_action.php">
                                                    <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                    <input type="hidden" name="action_type" value="reject">
                                                    <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                    <button class="btn red" type="submit"><i class="fa-solid fa-xmark"></i> Reject</button>
                                                </form>
                                            </div>
                                        </div>
                                        <div class="meta-box">
                                            <table>
                                                <thead><tr><th>Notification</th><th>Value</th></tr></thead>
                                                <tbody>
                                                    <tr><td>Semester</td><td><?= h($row['semester_description'] ?: $row['semester']) ?></td></tr>
                                                    <tr><td>Academic Year</td><td><?= h($row['academic_year']) ?></td></tr>
                                                    <tr><td>Student Notice</td><td><?= h(!empty($row['student_attended_notice_at']) ? date('M d, Y H:i', strtotime($row['student_attended_notice_at'])) : 'No notice') ?></td></tr>
                                                    <tr><td>Escalated</td><td><?= h(!empty($row['escalated_at']) ? date('M d, Y H:i', strtotime($row['escalated_at'])) : 'Not escalated') ?></td></tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                    <div class="review">
                                        <form method="post" action="missing%20marks/hod_mark_action.php">
                                            <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                            <input type="hidden" name="action_type" value="add_remark">
                                            <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                            <textarea name="remark" placeholder="Enter HoD follow-up remarks..." required></textarea>
                                            <div class="actions" style="border:0;margin:0;padding-top:10px">
                                                <button class="btn blue" type="submit"><i class="fa-regular fa-paper-plane"></i> Submit Remark</button>
                                            </div>
                                        </form>
                                        <?php foreach (($remarks_by_request[$request_id] ?? []) as $remark): ?>
                                            <div style="font-size:13px;color:#475569;border-top:1px solid #e2e8f0;padding-top:10px;margin-top:10px"><strong><?= h($remark['author']) ?>:</strong> <?= h($remark['remark']) ?></div>
                                        <?php endforeach; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'notifications'): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Missing Mark Notifications</h2>
                            <p>Student attended notices, escalations, and requests older than 72 hours.</p>
                        </div>
                    </div>
                    <div class="feed">
                        <?php if (empty($notifications)): ?>
                            <div class="empty">No notifications are waiting.</div>
                        <?php else: ?>
                            <?php foreach ($notifications as $row):
                                $created = strtotime($row['created_at'] ?? '');
                                $notice_text = !empty($row['student_attended_notice_at'])
                                    ? 'Student attended notice'
                                    : (strtolower($row['status'] ?? '') === 'escalated' ? 'Escalated' : 'Over 72 hours pending');
                            ?>
                                <div class="feed-item">
                                    <div>
                                        <strong><?= h($row['student_name']) ?></strong>
                                        <div style="color:#64748b;font-size:13px;margin-top:4px"><?= h($row['admission_no']) ?> | <?= h($row['unit_code']) ?> | <?= h($row['lecturer_name']) ?></div>
                                    </div>
                                    <span class="status <?= $created && (time() - $created) > 72 * 60 * 60 ? 'escalated' : '' ?>"><?= h($notice_text) ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'lecturers'): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Lecturers Action Overview</h2>
                            <p>Lecturers/facilitators attached to units in <?= h($hod_dept_name) ?>.</p>
                        </div>
                    </div>
                    <table style="width:100%;border-collapse:collapse">
                        <thead><tr><th>Lecturer</th><th>Email</th><th>Department Units</th><th>Open Requests</th></tr></thead>
                        <tbody>
                            <?php if (empty($lecturers)): ?>
                                <tr><td colspan="4"><div class="empty">No lecturer-unit assignments found for this department.</div></td></tr>
                            <?php else: ?>
                                <?php foreach ($lecturers as $lect):
                                    $open_count = 0;
                                    foreach ($requests as $row) {
                                        if (strtolower($row['lecturer_email'] ?? '') === strtolower($lect['facilitator_email'] ?? '') && strtolower($row['status'] ?? '') !== 'approved') {
                                            $open_count++;
                                        }
                                    }
                                ?>
                                    <tr>
                                        <td><strong><?= h($lect['facilitator_name']) ?></strong></td>
                                        <td><?= h($lect['facilitator_email'] ?: 'N/A') ?></td>
                                        <td><?= h($lect['unit_count']) ?></td>
                                        <td><span class="status <?= $open_count > 0 ? 'escalated' : 'approved' ?>"><?= $open_count ?> open</span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'profile'): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>HoD Profile</h2>
                        
                        </div>
                    </div>
                    <div style="padding:22px;color:#475569;line-height:1.8;font-size:14px">
                        <strong>HoD:</strong> <?= h($hod_name) ?><br>
                        <strong>Email:</strong> <?= h($hod_email ?: 'Not recorded') ?><br>
                        <strong>Department:</strong> <?= h($hod_dept_name) ?><br>
                        <strong>Department ID:</strong> <?= h($hod_dept_id) ?>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
<script>
document.querySelectorAll('[data-toggle-review]').forEach(function(button){
    button.addEventListener('click', function(){
        var card = document.getElementById('request-' + button.dataset.toggleReview);
        if (card) card.classList.toggle('open');
    });
});
</script>
</body>
</html>
