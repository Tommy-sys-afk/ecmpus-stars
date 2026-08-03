<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

if (
    !isset($_SESSION['user_type']) ||
    !in_array($_SESSION['user_type'], ['admin', 'lecturer'], true) ||
    ($_SESSION['user_type'] === 'admin' && !isset($_SESSION['admin_logged_in'])) ||
    ($_SESSION['user_type'] === 'lecturer' && !isset($_SESSION['lecturer_logged_in']))
) {
    header("Location: login.php");
    exit();
}

$is_direct_lecturer = ($_SESSION['user_type'] ?? '') === 'lecturer';
$lecturer_id = intval($is_direct_lecturer ? ($_SESSION['lecturer_id'] ?? 0) : ($_SESSION['admin_id'] ?? 0));
$lecturer_name = $is_direct_lecturer ? ($_SESSION['lecturer_name'] ?? 'Lecturer') : ($_SESSION['admin_name'] ?? 'Lecturer');
$lecturer_username = $is_direct_lecturer ? ($_SESSION['lecturer_email'] ?? '') : ($_SESSION['admin_username'] ?? '');
$lecturer_phone = $_SESSION['lecturer_phone'] ?? '';
$designation = strtolower(trim($_SESSION['designation'] ?? ''));

if (!$is_direct_lecturer && strpos($designation, 'lecturer') === false && strpos($designation, 'facilitator') === false) {
    // Staff who are not lecturers can still use admin_dashboard.php.
    header("Location: admin_dashboard.php");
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

$flash = $_SESSION['lecturer_dashboard_flash'] ?? '';
unset($_SESSION['lecturer_dashboard_flash']);
$active_page = $_GET['page'] ?? 'dashboard';
$search_query = trim($_GET['q'] ?? '');

$facilitator_table = null;
foreach (['course_facilitors', 'course_facilitators'] as $candidate_table) {
    if (db_table_exists($conn, $candidate_table)) {
        $facilitator_table = $candidate_table;
        break;
    }
}
$has_module_column = $facilitator_table && db_column_exists($conn, $facilitator_table, 'module_code');
$has_sem_column = $facilitator_table && db_column_exists($conn, $facilitator_table, 'sem_code');
if ($has_module_column && $has_sem_column) {
    $fac_unit_expr = "COALESCE(NULLIF(TRIM(`module_code`), ''), NULLIF(TRIM(`sem_code`), ''))";
} elseif ($has_module_column) {
    $fac_unit_expr = "TRIM(`module_code`)";
} elseif ($has_sem_column) {
    $fac_unit_expr = "TRIM(`sem_code`)";
} else {
    $fac_unit_expr = "''";
}
$fac_unit_key_sql = "REPLACE($fac_unit_expr, ' ', '')";
$fac_title_column = $facilitator_table && db_column_exists($conn, $facilitator_table, 'module_title') ? 'module_title' : 'module_code';

$assigned_units = [];
if ($facilitator_table) {
    $facilitator_sql = "
        SELECT DISTINCT
            NULLIF(TRIM($fac_unit_expr), '') AS unit_code,
            COALESCE(NULLIF(TRIM(`$fac_title_column`), ''), NULLIF(TRIM($fac_unit_expr), '')) AS unit_name
        FROM `$facilitator_table`
        WHERE facilitator_name = ?
           OR facilitator_email = ?
           OR facilitator_phone_number = ?
        ORDER BY unit_code
    ";
    $fac_stmt = $conn->prepare($facilitator_sql);
    $fac_stmt->bind_param("sss", $lecturer_name, $lecturer_username, $lecturer_phone);
    $fac_stmt->execute();
    $fac_res = $fac_stmt->get_result();
    while ($unit = $fac_res->fetch_assoc()) {
        $code = trim($unit['unit_code'] ?? '');
        if ($code !== '') {
            $assigned_units[$code] = [
                'code' => $code,
                'name' => trim($unit['unit_name'] ?? '')
            ];
        }
    }
}

if (!empty($assigned_units) && db_table_exists($conn, 'programme_module')) {
    $unit_codes_for_names = array_keys($assigned_units);
    $name_placeholders = implode(',', array_fill(0, count($unit_codes_for_names), "REPLACE(?, ' ', '')"));
    $name_sql = "SELECT code, name FROM programme_module WHERE REPLACE(code, ' ', '') IN ($name_placeholders)";
    $name_stmt = $conn->prepare($name_sql);
    $name_types = str_repeat('s', count($unit_codes_for_names));
    $name_stmt->bind_param($name_types, ...$unit_codes_for_names);
    $name_stmt->execute();
    $name_res = $name_stmt->get_result();
    while ($name_row = $name_res->fetch_assoc()) {
        foreach ($assigned_units as $assigned_code => $assigned_unit) {
            if (strtoupper(str_replace(' ', '', $assigned_code)) === strtoupper(str_replace(' ', '', $name_row['code'] ?? ''))) {
                $assigned_units[$assigned_code]['name'] = trim($name_row['name'] ?? '');
            }
        }
    }
}

$has_assigned_scope = count($assigned_units) > 0;
$requests = [];
$remarks_by_request = [];
$assigned_codes = array_keys($assigned_units);
$where_parts = [];
$params = [];
$types = "";

if ($has_assigned_scope) {
    $placeholders = implode(',', array_fill(0, count($assigned_codes), '?'));
    $where_parts[] = "REPLACE(mmr.unit_code, ' ', '') IN (" . implode(',', array_fill(0, count($assigned_codes), "REPLACE(?, ' ', '')")) . ")";
    foreach ($assigned_codes as $code) {
        $params[] = $code;
        $types .= "s";
    }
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
    LEFT JOIN semester sem ON mmr.semester = sem.start_date
";

if ($facilitator_table) {
    $base_sql .= "
    LEFT JOIN (
        SELECT
            $fac_unit_key_sql AS clean_module_code,
            MIN(facilitator_name) AS facilitator_name,
            MIN(facilitator_email) AS facilitator_email
        FROM `$facilitator_table`
        GROUP BY $fac_unit_key_sql
    ) cf ON cf.clean_module_code = REPLACE(mmr.unit_code, ' ', '')
";
} else {
    $base_sql .= "
    LEFT JOIN (
        SELECT '' AS clean_module_code, 'Not assigned' AS facilitator_name, '' AS facilitator_email
    ) cf ON 1 = 0
";
}

if (!empty($where_parts)) {
    $base_sql .= " WHERE " . implode(" AND ", $where_parts);
}
$base_sql .= " ORDER BY FIELD(LOWER(mmr.status), 'pending', 'under review', 'escalated', 'approved', 'rejected'), mmr.created_at DESC";

$req_stmt = $conn->prepare($base_sql);
if (!empty($params)) {
    $req_stmt->bind_param($types, ...$params);
}
$req_stmt->execute();
$req_res = $req_stmt->get_result();
while ($row = $req_res->fetch_assoc()) {
    $requests[] = $row;
}

if (!empty($requests)) {
    $ids = array_map(function($r) {
        return intval($r['id']);
    }, $requests);
    $id_list = implode(',', $ids);
    $remark_res = $conn->query("SELECT * FROM lecturer_missing_mark_remarks WHERE request_id IN ($id_list) ORDER BY created_at ASC");
    while ($remark = $remark_res->fetch_assoc()) {
        $remarks_by_request[intval($remark['request_id'])][] = $remark;
    }
}

$stats = [
    'total' => count($requests),
    'pending' => 0,
    'under_review' => 0,
    'resolved' => 0,
    'escalated' => 0
];

foreach ($requests as $row) {
    $status = strtolower(trim($row['status'] ?? 'pending'));
    if ($status === 'pending') $stats['pending']++;
    if ($status === 'under review' || $status === 'under_review') $stats['under_review']++;
    if ($status === 'approved' || $status === 'resolved') $stats['resolved']++;
    if ($status === 'escalated') $stats['escalated']++;
}

$filtered_requests = $requests;
if ($search_query !== '') {
    $needle = strtolower($search_query);
    $filtered_requests = array_values(array_filter($requests, function($row) use ($needle) {
        return strpos(strtolower($row['admission_no'] ?? ''), $needle) !== false
            || strpos(strtolower($row['student_name'] ?? ''), $needle) !== false
            || strpos(strtolower($row['unit_code'] ?? ''), $needle) !== false;
    }));
}

$marks_table = null;
foreach (['uploaded_marks', 'marks_uploads', 'student_marks', 'marks_records', 'uploaded_marks_records'] as $candidate) {
    if (db_table_exists($conn, $candidate)) {
        $marks_table = $candidate;
        break;
    }
}

$marks_by_key = [];
if ($marks_table) {
    $reg_col = db_column_exists($conn, $marks_table, 'admission_no') ? 'admission_no' : (db_column_exists($conn, $marks_table, 'reg_no') ? 'reg_no' : null);
    $unit_col = db_column_exists($conn, $marks_table, 'unit_code') ? 'unit_code' : (db_column_exists($conn, $marks_table, 'module_code') ? 'module_code' : null);
    $cat_col = db_column_exists($conn, $marks_table, 'cat_marks') ? 'cat_marks' : (db_column_exists($conn, $marks_table, 'cat') ? 'cat' : null);
    $total_col = db_column_exists($conn, $marks_table, 'total_marks') ? 'total_marks' : (db_column_exists($conn, $marks_table, 'total') ? 'total' : null);
    if ($reg_col && $unit_col) {
        $marks_res = $conn->query("SELECT `$reg_col` AS reg_no, `$unit_col` AS unit_code" . ($cat_col ? ", `$cat_col` AS cat_marks" : ", NULL AS cat_marks") . ($total_col ? ", `$total_col` AS total_marks" : ", NULL AS total_marks") . " FROM `$marks_table`");
        while ($mark = $marks_res->fetch_assoc()) {
            $key = strtoupper(trim($mark['reg_no'] ?? '')) . '|' . strtoupper(str_replace(' ', '', trim($mark['unit_code'] ?? '')));
            $marks_by_key[$key] = $mark;
        }
    }
}

$matched_count = 0;
foreach ($requests as $row) {
    $key = strtoupper(trim($row['admission_no'] ?? '')) . '|' . strtoupper(str_replace(' ', '', trim($row['unit_code'] ?? '')));
    if (isset($marks_by_key[$key])) $matched_count++;
}

$assigned_display = $has_assigned_scope
    ? implode(', ', array_map(function($unit) {
        return $unit['name'] ? $unit['code'] . ' (' . $unit['name'] . ')' : $unit['code'];
    }, $assigned_units))
    : 'All units visible until lecturer-unit assignments are configured';

$hour = intval(date('G'));
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Lecturer Dashboard</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{--blue:#0ea5d9;--blue-dark:#0284c7;--gold:#e5941a;--green:#22c55e;--red:#ef4444;--ink:#212529;--muted:#728197;--line:#e7ecf2;--shell:#f5f7fa;--nav:#08a4d8}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;background:var(--shell);color:var(--ink);font-family:Inter,Arial,sans-serif}
.app{display:flex;min-height:100vh}
.sidebar{position:fixed;inset:0 auto 0 0;width:280px;background:var(--nav);color:#fff;display:flex;flex-direction:column;box-shadow:3px 0 16px rgba(15,23,42,.08);z-index:20}
.brand{display:flex;gap:12px;align-items:center;padding:16px 16px 14px}
.brand img{width:54px;height:54px;border-radius:50%;background:#fff;padding:3px}
.brand h1{font-size:17px;margin:0 0 4px;font-weight:800}
.brand p{font-size:12px;margin:0;color:#e5f8ff;font-weight:600}
.scope{margin:6px 16px 24px;padding:11px 14px;border-radius:8px;background:rgba(255,255,255,.13);font-size:13px;font-weight:800}
.nav{display:flex;flex-direction:column;gap:6px;padding:0 8px;flex:1}
.nav a{display:flex;align-items:center;gap:14px;padding:14px 16px;border-radius:8px;color:#e8f8fd;text-decoration:none;font-size:15px;font-weight:800}
.nav a.active,.nav a:hover{background:#ec9b12;color:#fff}
.nav i{width:20px;text-align:center}
.side-foot{padding:18px 16px;border-top:1px solid rgba(255,255,255,.16);font-size:12px;line-height:1.45;text-align:center;color:#daf6ff}
.main{margin-left:280px;min-height:100vh;width:calc(100% - 280px)}
.topbar{height:86px;background:#fff;border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 24px 0 36px}
.welcome h2{margin:0 0 8px;font-size:28px;line-height:1.1;font-weight:800;color:#111827}
.welcome p{margin:0;color:#7d8aa1;font-size:14px;font-weight:600}
.profile{display:flex;align-items:center;gap:16px}
.bell{width:42px;height:42px;border:1px solid var(--line);border-radius:10px;display:grid;place-items:center;color:#64748b;background:#fff}
.profile-text{text-align:right}
.profile-text strong{display:block;font-size:14px;color:#111827}
.profile-text span{font-size:12px;color:#64748b;font-weight:700}
.avatar{width:48px;height:48px;border-radius:50%;display:grid;place-items:center;background:var(--blue);color:#fff;font-weight:800;font-size:18px}
.content{padding:24px 36px 42px}
.section-title{margin:0 0 14px;font-size:20px;color:var(--blue);font-weight:800}
.flash{margin-bottom:18px;padding:13px 15px;border-radius:8px;background:#ecfdf5;color:#047857;border:1px solid #bbf7d0;font-size:14px;font-weight:800}
.stats{display:grid;grid-template-columns:repeat(5,minmax(160px,1fr));gap:16px;margin-bottom:26px}
.stat{position:relative;min-height:134px;background:#fff;border:1px solid var(--line);border-radius:12px;padding:25px 24px;box-shadow:0 2px 8px rgba(15,23,42,.08)}
.stat h3{margin:0 58px 16px 0;color:#718096;font-size:13px;line-height:1.3;text-transform:uppercase;letter-spacing:.04em;font-weight:800}
.stat strong{font-size:34px;color:#111827;line-height:1}
.stat .icon{position:absolute;right:22px;top:22px;width:48px;height:48px;border-radius:10px;display:grid;place-items:center;color:#fff;box-shadow:0 7px 14px rgba(15,23,42,.16)}
.panel{background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 2px 8px rgba(15,23,42,.06);overflow:hidden;margin-bottom:26px}
.panel-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;padding:22px 24px;border-bottom:1px solid #edf2f7}
.panel-head h2{margin:0 0 7px;font-size:21px;color:#111827}
.panel-head p{margin:0;color:#64748b;font-size:14px}
.search{position:relative;width:min(420px,100%)}
.search input{width:100%;height:42px;border:1px solid #dbe3ec;border-radius:8px;padding:0 40px 0 38px;font-size:14px;outline:none;background:#f8fafc}
.search input:focus{border-color:var(--blue);background:#fff;box-shadow:0 0 0 4px rgba(14,165,217,.12)}
.search i{position:absolute;left:13px;top:13px;color:#94a3b8}
.queue-list{padding:18px;display:grid;gap:14px}
.request-card{border:1px solid #e8edf4;border-radius:12px;background:#fff;overflow:hidden;box-shadow:0 2px 7px rgba(15,23,42,.05)}
.request-main{display:grid;grid-template-columns:minmax(0,1fr) minmax(380px,.9fr);gap:16px;padding:16px}
.info-box{background:#f8fafc;border-radius:10px;padding:15px;display:grid;gap:14px}
.row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.field span{display:block;font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;font-weight:800;margin-bottom:5px}
.field strong{display:block;font-size:14px;color:#334155;line-height:1.35}
.mono{font-family:Consolas,monospace}
.status{display:inline-flex;align-items:center;border-radius:999px;padding:5px 10px;font-size:12px;font-weight:800;border:1px solid #fed7aa;background:#fff7ed;color:#c2410c;text-transform:capitalize}
.status.approved,.status.resolved{background:#ecfdf5;color:#047857;border-color:#bbf7d0}
.status.escalated{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.status.under-review{background:#e0f2fe;color:#0369a1;border-color:#bae6fd}
.actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;padding-top:13px;border-top:1px solid #e2e8f0}
.btn{border:0;border-radius:8px;padding:10px 13px;font-size:12px;font-weight:800;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:7px;min-height:38px}
.btn.blue{background:var(--blue);color:#fff}.btn.blue:hover{background:#008fc4}
.btn.green{background:#16a34a;color:#fff}.btn.green:hover{background:#15803d}
.btn.light{background:#f8fafc;color:#334155;border:1px solid #dbe3ec}.btn.light:hover{background:#eef2f7}
.btn.red{background:#fee2e2;color:#b91c1c}.btn.red:hover{background:#fecaca}
.marks-table{border:1px solid #dfe7ef;border-radius:10px;overflow:hidden;background:#fff;height:max-content}
table{width:100%;border-collapse:collapse}
th{background:#f8fafc;color:#7d8aa1;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;padding:11px;font-weight:800}
td{padding:13px 11px;border-top:1px solid #f1f5f9;font-size:13px;color:#475569;vertical-align:middle}
.match{display:inline-flex;gap:6px;align-items:center;border-radius:999px;background:#ecfdf5;color:#047857;border:1px solid #bbf7d0;padding:5px 9px;font-size:11px;font-weight:800}
.empty{min-height:96px;border:1px dashed #e2e8f0;border-radius:10px;display:flex;align-items:center;justify-content:center;text-align:center;color:#94a3b8;background:#fbfcfe;padding:18px}
.review{display:none;background:#f8fafc;border-top:1px solid #edf2f7;padding:16px}
.request-card.open .review{display:block}
textarea{width:100%;min-height:90px;border:1px solid #dbe3ec;border-radius:8px;padding:12px;font-family:inherit;font-size:14px;resize:vertical;outline:none}
textarea:focus{border-color:var(--blue);box-shadow:0 0 0 4px rgba(14,165,217,.12)}
.remark{font-size:13px;color:#475569;border-top:1px solid #e2e8f0;padding-top:10px;margin-top:10px}
.remark strong{color:#111827}
.notifications{padding:0 0 18px}
.notice-feed{min-height:96px;border:1px dashed #e2e8f0;border-radius:10px;background:#fff;display:grid;place-items:center;color:#94a3b8;margin-top:12px}
.notif-item{display:flex;justify-content:space-between;gap:14px;padding:14px 0;border-bottom:1px solid #eef2f7}
.notif-item:last-child{border-bottom:0}
.modal{position:fixed;inset:0;background:rgba(15,23,42,.55);display:none;align-items:center;justify-content:center;padding:24px;z-index:60}
.modal.open{display:flex}
.modal-card{width:min(960px,100%);max-height:86vh;overflow:auto;background:#fff;border-radius:12px;box-shadow:0 24px 60px rgba(15,23,42,.3)}
.modal-head{display:flex;justify-content:space-between;align-items:center;padding:18px 20px;background:linear-gradient(135deg,#0284c7,#0ea5d9);color:#fff}
.modal-head h2{margin:0;font-size:19px}.modal-head button{border:0;background:rgba(255,255,255,.18);color:#fff;border-radius:8px;width:36px;height:36px;cursor:pointer}
.modal-body{padding:18px}
@media(max-width:1180px){.stats{grid-template-columns:repeat(2,minmax(160px,1fr))}.request-main{grid-template-columns:1fr}}
@media(max-width:760px){.sidebar{position:relative;width:100%;min-height:auto}.app{display:block}.main{margin-left:0;width:100%}.topbar{height:auto;align-items:flex-start;gap:14px;padding:18px;flex-direction:column}.content{padding:18px}.profile{text-align:left}.profile-text{text-align:left}.stats{grid-template-columns:1fr}.panel-head{display:block}.search{margin-top:14px}.row{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="app">
    <aside class="sidebar">
        <div class="brand">
            <img src="images/logo.jpg" alt="Maseno University">
            <div>
                <h1>Maseno University</h1>
                <p>Fountain of Excellence</p>
            </div>
        </div>
        <div class="scope">Security Scope: Lecturer</div>
        <nav class="nav">
            <a href="lecturer_dashboard.php" class="<?= $active_page === 'dashboard' ? 'active' : '' ?>"><i class="fa-solid fa-table-cells-large"></i>Dashboard</a>
            <a href="lecturer_dashboard.php?page=queue" class="<?= $active_page === 'queue' ? 'active' : '' ?>"><i class="fa-solid fa-list-check"></i>Request Queue</a>
            <a href="lecturer_dashboard.php?page=notifications" class="<?= $active_page === 'notifications' ? 'active' : '' ?>"><i class="fa-regular fa-bell"></i>Notifications</a>
            <a href="lecturer_dashboard.php?page=settings" class="<?= $active_page === 'settings' ? 'active' : '' ?>"><i class="fa-solid fa-gear"></i>Settings</a>
            <a href="logout.php"><i class="fa-solid fa-arrow-right-from-bracket"></i>Logout</a>
        </nav>
        <div class="side-foot">&copy; Copyright Maseno University <?= date('Y') ?>. All Rights Reserved.</div>
    </aside>

    <main class="main">
        <header class="topbar">
            <div class="welcome">
                <h2><?= h($greeting) ?>, <?= h($lecturer_name) ?>.</h2>
                <p><?= date('l, d F Y \a\t H:i') ?></p>
            </div>
            <div class="profile">
                <div class="bell"><i class="fa-regular fa-bell"></i></div>
                <div class="profile-text">
                    <strong><?= h($lecturer_name) ?></strong>
                    <span><?= h($lecturer_username ?: 'lecturer session') ?></span>
                </div>
                <div class="avatar"><?= h(strtoupper(substr($lecturer_name, 0, 1))) ?></div>
            </div>
        </header>

        <section class="content">
            <?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>

            <?php if ($active_page === 'dashboard'): ?>
                <h1 class="section-title">Dashboard Overview</h1>
                <div class="stats">
                    <div class="stat"><h3>Assigned Requests</h3><strong><?= $stats['total'] ?></strong><span class="icon" style="background:var(--blue)"><i class="fa-solid fa-inbox"></i></span></div>
                    <div class="stat"><h3>Pending Requests</h3><strong><?= $stats['pending'] ?></strong><span class="icon" style="background:var(--gold)"><i class="fa-regular fa-clock"></i></span></div>
                    <div class="stat"><h3>Under Review Requests</h3><strong><?= $stats['under_review'] ?></strong><span class="icon" style="background:var(--blue)"><i class="fa-solid fa-magnifying-glass"></i></span></div>
                    <div class="stat"><h3>Resolved Cases</h3><strong><?= $stats['resolved'] ?></strong><span class="icon" style="background:var(--green)"><i class="fa-regular fa-circle-check"></i></span></div>
                    <div class="stat"><h3>Escalated Requests</h3><strong><?= $stats['escalated'] ?></strong><span class="icon" style="background:var(--red)"><i class="fa-solid fa-triangle-exclamation"></i></span></div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'queue' && $matched_count > 0): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2><i class="fa-regular fa-circle-check" style="color:#16a34a"></i> Verification Center</h2>
                            <p><?= $matched_count ?> request<?= $matched_count === 1 ? '' : 's' ?> with available marks ready for verification</p>
                        </div>
                        <button class="btn blue" type="button" data-open-modal="recordsModal"><i class="fa-solid fa-table-list"></i> View All Records</button>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'dashboard' || $active_page === 'queue'): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Request Queue</h2>
                            <p>Units assigned: <?= h($assigned_display) ?></p>
                        </div>
                        <form class="search" method="get">
                            <?php if ($active_page !== 'dashboard'): ?><input type="hidden" name="page" value="<?= h($active_page) ?>"><?php endif; ?>
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="search" name="q" value="<?= h($search_query) ?>" placeholder="Search by reg no, unit code, or student name">
                        </form>
                    </div>

                    <div class="queue-list">
                        <?php if (empty($filtered_requests)): ?>
                            <div class="empty">No requests for your assigned units.</div>
                        <?php else: ?>
                            <?php foreach ($filtered_requests as $row):
                                $status_key = strtolower(str_replace('_', ' ', trim($row['status'] ?? 'pending')));
                                $status_class = str_replace(' ', '-', $status_key);
                                $request_id = intval($row['id']);
                                $mark_key = strtoupper(trim($row['admission_no'] ?? '')) . '|' . strtoupper(str_replace(' ', '', trim($row['unit_code'] ?? '')));
                                $mark = $marks_by_key[$mark_key] ?? null;
                            ?>
                                <article class="request-card" id="request-<?= $request_id ?>">
                                    <div class="request-main">
                                        <div>
                                            <div class="info-box">
                                                <div class="row">
                                                    <div class="field"><span>Student Name</span><strong><?= h($row['student_name']) ?></strong></div>
                                                    <div class="field"><span>Status</span><strong><span class="status <?= h($status_class) ?>"><?= h($status_key === 'approved' ? 'resolved' : $status_key) ?></span></strong></div>
                                                </div>
                                                <div class="row">
                                                    <div class="field"><span>Reg No</span><strong class="mono"><?= h($row['admission_no']) ?></strong></div>
                                                    <div class="field"><span>Unit Code</span><strong><?= h($row['unit_code']) ?></strong></div>
                                                </div>
                                                <div class="row">
                                                    <div class="field"><span>Unit Name</span><strong><?= h($row['unit_name'] ?: 'N/A') ?></strong></div>
                                                    <div class="field"><span>Semester</span><strong><?= h($row['semester_description'] ?: $row['semester']) ?></strong></div>
                                                </div>
                                                <div class="row">
                                                    <div class="field"><span>Submitted</span><strong><?= h(!empty($row['created_at']) ? date('M d, Y', strtotime($row['created_at'])) : 'N/A') ?></strong></div>
                                                    <div class="field"><span>Academic Year</span><strong><?= h($row['academic_year'] ?? 'N/A') ?></strong></div>
                                                </div>
                                            </div>
                                            <div class="actions">
                                                <form method="post" action="missing%20marks/lecturer_mark_action.php">
                                                    <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                    <input type="hidden" name="action_type" value="under_review">
                                                    <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                    <button class="btn light" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Review Request</button>
                                                </form>
                                                <button class="btn light" type="button" data-toggle-review="<?= $request_id ?>"><i class="fa-regular fa-comment-dots"></i> Add Remarks</button>
                                                <form method="post" action="missing%20marks/lecturer_mark_action.php">
                                                    <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                    <input type="hidden" name="action_type" value="mark_resolved">
                                                    <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                    <button class="btn green" type="submit"><i class="fa-solid fa-check"></i> Mark Resolved</button>
                                                </form>
                                                <?php if ($status_key !== 'escalated' && $status_key !== 'approved'): ?>
                                                    <form method="post" action="missing%20marks/lecturer_mark_action.php">
                                                        <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                                        <input type="hidden" name="action_type" value="escalate">
                                                        <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                                        <button class="btn red" type="submit"><i class="fa-solid fa-triangle-exclamation"></i> Escalate</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </div>

                                        <div class="marks-table">
                                            <table>
                                                <thead><tr><th>Reg No</th><th>Unit</th><th>CAT</th><th>Total</th><th>Verification</th></tr></thead>
                                                <tbody>
                                                <?php if ($mark): ?>
                                                    <tr>
                                                        <td class="mono"><strong><?= h($mark['reg_no']) ?></strong></td>
                                                        <td><strong style="color:var(--blue)"><?= h($mark['unit_code']) ?></strong></td>
                                                        <td><?= h($mark['cat_marks'] ?? '-') ?></td>
                                                        <td><?= h($mark['total_marks'] ?? '-') ?></td>
                                                        <td><span class="match"><i class="fa-regular fa-circle-check"></i> Match Found</span></td>
                                                    </tr>
                                                <?php else: ?>
                                                    <tr><td colspan="5" style="text-align:center;color:#94a3b8;text-transform:uppercase;font-size:11px;font-weight:800;padding:28px">No marks found</td></tr>
                                                <?php endif; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                    <div class="review">
                                        <form method="post" action="missing%20marks/lecturer_mark_action.php">
                                            <input type="hidden" name="request_id" value="<?= $request_id ?>">
                                            <input type="hidden" name="action_type" value="add_remark">
                                            <input type="hidden" name="return_page" value="<?= h($active_page) ?>">
                                            <label for="remark-<?= $request_id ?>" style="display:block;font-size:12px;font-weight:800;color:#64748b;text-transform:uppercase;margin-bottom:8px">Add Remarks</label>
                                            <textarea id="remark-<?= $request_id ?>" name="remark" placeholder="Enter remarks or feedback for the student..." required></textarea>
                                            <div class="actions" style="border:0;padding-top:10px;margin:0">
                                                <button class="btn blue" type="submit"><i class="fa-regular fa-paper-plane"></i> Submit Remark</button>
                                            </div>
                                        </form>
                                        <?php foreach (($remarks_by_request[$request_id] ?? []) as $remark): ?>
                                            <div class="remark"><strong><?= h($remark['author']) ?>:</strong> <?= h($remark['remark']) ?></div>
                                        <?php endforeach; ?>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'dashboard' || $active_page === 'notifications'): ?>
                <div class="notifications">
                    <h2 style="margin:0 0 14px;font-size:21px;color:#111827">Unit-Scoped Notifications</h2>
                    <?php
                    $notices = array_values(array_filter($requests, function($row) {
                        return !empty($row['student_attended_notice_at']) || !empty($row['escalated_at']) || strtolower($row['status'] ?? '') === 'escalated';
                    }));
                    $notices = array_slice($notices, 0, 5);
                    ?>
                    <?php if (empty($notices)): ?>
                        <div class="notice-feed">No notifications yet.</div>
                    <?php else: ?>
                        <div class="panel" style="padding:4px 22px">
                            <?php foreach ($notices as $notice): ?>
                                <div class="notif-item">
                                    <div>
                                        <strong><?= h($notice['student_name']) ?></strong>
                                        <div style="color:#64748b;font-size:13px;margin-top:4px"><?= h($notice['unit_code']) ?> - <?= h($notice['unit_name']) ?></div>
                                    </div>
                                    <span class="status <?= strtolower($notice['status']) === 'escalated' ? 'escalated' : '' ?>">
                                        <?= !empty($notice['student_attended_notice_at']) ? 'Student attended notice' : h($notice['status']) ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($active_page === 'settings'): ?>
                <div class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Settings</h2>
                            <p>This view uses your staff login and course facilitator assignments.</p>
                        </div>
                    </div>
                    <div style="padding:22px 24px;color:#475569;font-size:14px;line-height:1.7">
                        <strong>Lecturer:</strong> <?= h($lecturer_name) ?><br>
                        <strong>Username/Email:</strong> <?= h($lecturer_username ?: 'Not recorded') ?><br>
                        <strong>Assigned Units:</strong> <?= h($assigned_display) ?>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>

<div class="modal" id="recordsModal" aria-hidden="true">
    <div class="modal-card">
        <div class="modal-head">
            <h2>Uploaded Marks Records</h2>
            <button type="button" data-close-modal="recordsModal"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="modal-body">
            <table>
                <thead><tr><th>Reg No</th><th>Student</th><th>Unit Code</th><th>CAT Marks</th><th>Total Marks</th><th>Status</th></tr></thead>
                <tbody>
                <?php $has_modal_rows = false; ?>
                <?php foreach ($requests as $row):
                    $mark_key = strtoupper(trim($row['admission_no'] ?? '')) . '|' . strtoupper(str_replace(' ', '', trim($row['unit_code'] ?? '')));
                    if (!isset($marks_by_key[$mark_key])) continue;
                    $has_modal_rows = true;
                    $mark = $marks_by_key[$mark_key];
                ?>
                    <tr>
                        <td class="mono"><?= h($row['admission_no']) ?></td>
                        <td><?= h($row['student_name']) ?></td>
                        <td><?= h($row['unit_code']) ?></td>
                        <td><?= h($mark['cat_marks'] ?? '-') ?></td>
                        <td><?= h($mark['total_marks'] ?? '-') ?></td>
                        <td><span class="match">Match Found</span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$has_modal_rows): ?><tr><td colspan="6" style="text-align:center;color:#94a3b8;padding:32px">No matching uploaded marks records are available.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('[data-toggle-review]').forEach(function(button){
    button.addEventListener('click', function(){
        var card = document.getElementById('request-' + button.dataset.toggleReview);
        if (card) card.classList.toggle('open');
    });
});
document.querySelectorAll('[data-open-modal]').forEach(function(button){
    button.addEventListener('click', function(){
        var modal = document.getElementById(button.dataset.openModal);
        if (modal) modal.classList.add('open');
    });
});
document.querySelectorAll('[data-close-modal]').forEach(function(button){
    button.addEventListener('click', function(){
        var modal = document.getElementById(button.dataset.closeModal);
        if (modal) modal.classList.remove('open');
    });
});
document.querySelectorAll('.modal').forEach(function(modal){
    modal.addEventListener('click', function(event){
        if (event.target === modal) modal.classList.remove('open');
    });
});
</script>
</body>
</html>
