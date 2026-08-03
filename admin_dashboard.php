<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

/* ==========================================================================
   GLOBAL ADMINISTRATIVE SECURITY GATE & ROLES
   ========================================================================== */
if (!isset($_SESSION['user_type']) || $_SESSION['user_type'] != 'admin' || !isset($_SESSION['admin_logged_in'])) {
    header("Location: login.php");
    exit();
}

$admin_name = $_SESSION['admin_name'] ?? 'Administrator';
$admin_id = isset($_SESSION['admin_id']) ? intval($_SESSION['admin_id']) : 0;

// Nelson (6, 7) working rules explicitly mapped
$is_system_authority = ($admin_id === 6 || $admin_id === 7);
$is_finance = ($admin_id === 4 || $admin_id === 7);
$can_view_financial_tabs = ($admin_id === 4 || $admin_id === 6 || $admin_id === 7);

$_SESSION['can_manage_registration'] = $is_system_authority;
$_SESSION['can_edit_fees'] = $is_finance;
$_SESSION['can_view_fees'] = $can_view_financial_tabs;

function admin_dashboard_table_columns(mysqli $conn, string $table): array {
    $columns = [];
    $stmt = $conn->prepare("
        SELECT COLUMN_NAME
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    if (!$stmt) {
        return $columns;
    }
    $stmt->bind_param("s", $table);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $columns[] = $row['COLUMN_NAME'];
    }
    return $columns;
}

function admin_dashboard_pick_column(array $available_columns, array $preferred_columns): string {
    foreach ($preferred_columns as $column) {
        if (in_array($column, $available_columns, true)) {
            return $column;
        }
    }
    return '';
}

function admin_dashboard_update_student_table(mysqli $conn, string $table, string $admission_no, string $detail_type, string $new_value): array {
    $allowed_tables = ['student', 'student_new'];
    if (!in_array($table, $allowed_tables, true)) {
        return ['status' => 'error', 'message' => 'Invalid table target.'];
    }

    $field_columns = [
        'id' => ['id_passport', 'id_no', 'id_number', 'passport_no', 'passport', 'national_id'],
        'phone' => ['phone', 'phone_no', 'phone_number', 'mobile', 'mobile_no', 'mobile_number', 'telephone', 'tel_no', 'contact', 'contact_no', 'student_phone', 'student_phone_number'],
        'name' => ['name', 'student_name', 'full_name', 'fullname']
    ];

    if (!isset($field_columns[$detail_type])) {
        return ['status' => 'error', 'message' => 'Invalid detail type.'];
    }

    $columns = admin_dashboard_table_columns($conn, $table);
    if (empty($columns)) {
        return ['status' => 'warning', 'message' => "`$table` table was not found or has no readable columns."];
    }

    $admission_column = admin_dashboard_pick_column($columns, ['admission_no', 'adm_no', 'admission_number', 'registration_number']);
    $target_column = admin_dashboard_pick_column($columns, $field_columns[$detail_type]);

    if ($admission_column === '') {
        return ['status' => 'warning', 'message' => "`$table` has no supported admission number column."];
    }
    if ($target_column === '') {
        return ['status' => 'warning', 'message' => "`$table` has no supported column for this detail."];
    }

    $safe_table = "`" . str_replace("`", "``", $table) . "`";
    $safe_target_column = "`" . str_replace("`", "``", $target_column) . "`";
    $safe_admission_column = "`" . str_replace("`", "``", $admission_column) . "`";

    $update_stmt = $conn->prepare("UPDATE $safe_table SET $safe_target_column = ? WHERE $safe_admission_column = ?");
    if (!$update_stmt) {
        return ['status' => 'error', 'message' => "`$table` update could not be prepared."];
    }
    $update_stmt->bind_param("ss", $new_value, $admission_no);
    $update_stmt->execute();

    $check_stmt = $conn->prepare("SELECT COUNT(*) AS total FROM $safe_table WHERE $safe_admission_column = ?");
    if (!$check_stmt) {
        return ['status' => 'error', 'message' => "`$table` update ran, but verification failed."];
    }
    $check_stmt->bind_param("s", $admission_no);
    $check_stmt->execute();
    $record_count = intval($check_stmt->get_result()->fetch_assoc()['total'] ?? 0);

    if ($record_count === 0) {
        return ['status' => 'warning', 'message' => "`$table` has no student with admission number $admission_no."];
    }

    return [
        'status' => 'success',
        'message' => "`$table` updated successfully using column `$target_column`."
    ];
}

/* ==========================================================================
   FORM PROCESSOR: PORTAL SWITCH CONTROL
   ========================================================================== */
$action_msg = "";
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['dashboard_action'])) {
    $action = $_POST['dashboard_action'];
    if ($action === 'update_student_details') {
        $admission_no = trim($_POST['admission_no'] ?? '');
        $detail_type = trim($_POST['detail_type'] ?? '');
        $new_value = trim($_POST['new_value'] ?? '');

        if (empty($admission_no)) {
            $action_msg = "<div class='alert alert-danger'>❌ Please enter a valid admission number.</div>";
        } elseif (!in_array($detail_type, ['id', 'name', 'phone'], true)) {
            $action_msg = "<div class='alert alert-danger'>❌ Invalid detail item selected for update.</div>";
        } elseif ($new_value === '') {
            $action_msg = "<div class='alert alert-danger'>❌ Please enter a new value to update.</div>";
        } else {
            $tables_updated = [];

            // 1. Update table 'student' if record exists
            $stmt_s = $conn->prepare("SELECT admission_no FROM student WHERE admission_no = ?");
            if ($stmt_s) {
                $stmt_s->bind_param("s", $admission_no);
                $stmt_s->execute();
                $found_s = $stmt_s->get_result()->num_rows > 0;
                $stmt_s->close();

                if ($found_s) {
                    $col_s = ($detail_type === 'id') ? 'id' : (($detail_type === 'phone') ? 'telephone' : 'name');
                    $up_s = $conn->prepare("UPDATE student SET `$col_s` = ? WHERE admission_no = ?");
                    if ($up_s) {
                        $up_s->bind_param("ss", $new_value, $admission_no);
                        $up_s->execute();
                        $up_s->close();
                        $tables_updated[] = "<code>student</code> (field: <strong>$col_s</strong>)";
                    }
                }
            }

            // 2. Update table 'student_new' if record exists
            $stmt_sn = $conn->prepare("SELECT admission_no FROM student_new WHERE admission_no = ?");
            if ($stmt_sn) {
                $stmt_sn->bind_param("s", $admission_no);
                $stmt_sn->execute();
                $found_sn = $stmt_sn->get_result()->num_rows > 0;
                $stmt_sn->close();

                if ($found_sn) {
                    $col_sn = ($detail_type === 'id') ? 'id_passport' : (($detail_type === 'phone') ? 'telephone' : 'name');
                    $up_sn = $conn->prepare("UPDATE student_new SET `$col_sn` = ? WHERE admission_no = ?");
                    if ($up_sn) {
                        $up_sn->bind_param("ss", $new_value, $admission_no);
                        $up_sn->execute();
                        $up_sn->close();
                        $tables_updated[] = "<code>student_new</code> (field: <strong>$col_sn</strong>)";
                    }
                }
            }

            if (!empty($tables_updated)) {
                $label_map = ['id' => 'ID / Passport Number', 'name' => 'Name', 'phone' => 'Phone Number'];
                $field_label = $label_map[$detail_type];
                $action_msg = "<div class='alert alert-success'>✔ Successfully updated <strong>" . htmlspecialchars($field_label) . "</strong> to \"<strong>" . htmlspecialchars($new_value) . "</strong>\" for Admission No: <strong>" . htmlspecialchars($admission_no) . "</strong> in " . implode(" and ", $tables_updated) . ".</div>";
            } else {
                $action_msg = "<div class='alert alert-danger'>⚠️ Admission number \"<strong>" . htmlspecialchars($admission_no) . "</strong>\" was not found in either <code>student</code> or <code>student_new</code> database table. No records were updated.</div>";
            }
        }
    } else {
        if (!$is_system_authority) {
            $action_msg = "<div class='alert alert-danger'>❌ Access Denied: Profile permissions do not grant management access.</div>";
        } else {
            if ($_POST['dashboard_action'] === 'toggle_status') {
                $status = intval($_POST['status_value']);
                $_SESSION['global_portal_gate_status'] = $status;
                $action_msg = ($status === 1) 
                    ? "<div class='alert alert-success'>✔ Global Unit Registration Portal has been opened to all students.</div>"
                    : "<div class='alert alert-danger'>🔒 Global Unit Registration Portal has been locked down completely.</div>";
            }
            if ($_POST['dashboard_action'] === 'send_notification') {
                $msg = trim($_POST['notice_message']);
                $action_msg = "<div class='alert alert-info'>ℹ Broadcast Notification Sent: \"" . htmlspecialchars($msg) . "\"</div>";
            }
        }
    }
}

// Session gate state manager
$portal_is_open = isset($_SESSION['global_portal_gate_status']) ? intval($_SESSION['global_portal_gate_status']) : 1;

/* ==========================================================================
   DYNAMIC EXECUTIVE REAL-TIME METRICS
   ========================================================================== */
$total_stud_q = $conn->query("SELECT COUNT(*) as total FROM student_new WHERE is_active = 1");
$total_students = $total_stud_q->fetch_assoc()['total'] ?? 0;

$reg_stud_q = $conn->query("SELECT COUNT(DISTINCT id) as total FROM student_module");
$registered_students = $reg_stud_q->fetch_assoc()['total'] ?? 0;

$pending_students = max(0, $total_students - $registered_students);
$registration_percentage = ($total_students > 0) ? round(($registered_students / $total_students) * 100, 1) : 0;

$units_q = $conn->query("SELECT COUNT(*) total FROM programme_module WHERE on_offer = 1");
$total_units_offered = $units_q->fetch_assoc()['total'] ?? 0;

/* ==========================================================================
   COMPILING SYSTEM-WIDE FACULTY STATISTICS DYNAMICALLY (FIXED JOIN)
   ========================================================================== */
$faculty_data = [];
$fac_query = $conn->query("
    SELECT DISTINCT faculty_code 
    FROM programme_module 
    WHERE faculty_code IS NOT NULL AND faculty_code != ''
");

while($f_row = $fac_query->fetch_assoc()) {
    $f_code = $f_row['faculty_code'];
    
    // Total students belonging to this specific school matching code criteria
    $f_tot_q = $conn->prepare("SELECT COUNT(*) as cnt FROM student_new WHERE (programme LIKE ? OR programme_id LIKE ?) AND is_active = 1");
    $search_pattern = "%" . $f_code . "%";
    $f_tot_q->bind_param("ss", $search_pattern, $search_pattern);
    $f_tot_q->execute();
    $f_total = $f_tot_q->get_result()->fetch_assoc()['cnt'] ?? 0;
    
    // FIXED JOIN: Connecting datasets via standard admission parameters instead of non-existent column structures
    $f_reg_q = $conn->prepare("
        SELECT COUNT(DISTINCT sm.id) as cnt 
        FROM student_module sm 
        JOIN student_new sn ON sm.id = sn.registration_index
        WHERE sn.programme LIKE ? OR sn.programme_id LIKE ?
    ");
    $f_reg_q->bind_param("ss", $search_pattern, $search_pattern);
    $f_reg_q->execute();
    $f_registered = $f_reg_q->get_result()->fetch_assoc()['cnt'] ?? 0;

    // Safety fallback logic for base counters inside DB layers
    if($f_total == 0 && $f_registered > 0) { $f_total = $f_registered; }
    if($f_registered > $f_total) { $f_total = $f_registered; }
    
    $f_pending = max(0, $f_total - $f_registered);
    $f_pct = ($f_total > 0) ? round(($f_registered / $f_total) * 100, 1) : 0;
    
    if($f_total > 0 || $f_registered > 0) {
        $faculty_data[$f_code] = [
            'name' => "School of " . htmlspecialchars($f_code),
            'total' => $f_total,
            'registered' => $f_registered,
            'pending' => $f_pending,
            'percentage' => $f_pct
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>University Registration Intelligence Console</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
:root {
    --blue: #0ea5d9;
    --blue-dark: #0284c7;
    --gold: #e5941a;
    --nav: #08a4d8;
    --shell: #f5f7fa;
    --ink: #212529;
    --muted: #728197;
    --line: #e7ecf2;
    --success: #22c55e;
    --warning: #e5941a;
    --danger: #ef4444;
    --border: #e7ecf2;
    --text-dark: #212529;
    --text-muted: #728197;
    --bg-light: #f5f7fa;
}

* { margin:0; padding:0; box-sizing:border-box; font-family:'Inter', sans-serif; }
body { background: var(--bg-light); color: var(--text-dark); display: flex; min-height: 100vh; }

/* Expanded Modern Sidebar Navigation Structure */
.sidebar { width: 280px; background: var(--nav); color: white; display: flex; flex-direction: column; position: fixed; top: 0; bottom: 0; left: 0; z-index: 100; box-shadow: 3px 0 16px rgba(15,23,42,.08); }
.logo-area { padding: 25px; text-align: center; background: rgba(0,0,0,0.15); border-bottom: 1px solid rgba(255,255,255,0.05); }
.logo-area img { width: 60px; height: 60px; background: white; padding: 3px; border-radius: 50%; margin-bottom: 8px; }
.logo-area h2 { font-size: 15px; font-weight: 700; color: #fff; letter-spacing: 0.5px; }
.logo-area p { font-size: 11px; color: #e5f8ff; }

.menu-wrapper { flex: 1; overflow-y: auto; padding: 15px 0; }
.menu-list { list-style: none; }
.menu-list a { display: flex; align-items: center; padding: 12px 25px; color: #e8f8fd; text-decoration: none; font-size: 14px; font-weight: 500; border-left: 4px solid transparent; transition: all 0.2s; }
.menu-list a:hover, .menu-list a.active { background: #ec9b12; color: white; border-left-color: transparent; }
.menu-parent { position: relative; }
.submenu { display: none; margin: 0 10px 8px 18px; padding: 6px 0; list-style: none; background: rgba(255,255,255,0.08); border-radius: 8px; }
.menu-parent:hover .submenu, .menu-parent:focus-within .submenu, .menu-parent.open .submenu { display: block; }
.submenu a { padding: 10px 18px 10px 28px; font-size: 12px; border-left: 0; border-radius: 6px; color: #e8f8fd; }
.submenu a:hover, .submenu a.active { background: rgba(236,155,18,0.95); color: #fff; }
.menu-toggle { display:none; border:0; width:40px; height:40px; border-radius:8px; background:var(--blue); cursor:pointer; }
.menu-toggle span { display:block; width:18px; height:2px; margin:3px auto; background:#fff; border-radius:2px; }

.sidebar-footer { padding: 15px 20px; border-top: 1px solid rgba(255,255,255,0.05); background: rgba(0,0,0,0.1); }
.sidebar-footer .logout-system { display:flex; align-items:center; justify-content:center; padding:12px 14px; border-radius:8px; color:#e8f8fd; text-decoration:none; font-size:14px; font-weight:700; transition:all .2s; }
.sidebar-footer .logout-system:hover { background:#ec9b12; color:#fff; }

/* Main Application Layout Canvas */
.main-wrapper { margin-left: 280px; width: calc(100% - 280px); display: flex; flex-direction: column; min-height: 100vh; }
.top-nav { background: white; padding: 15px 30px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border); }
.top-nav h1 { font-size: 18px; font-weight: 700; color: var(--ink); }
.user-profile { display: flex; align-items: center; gap: 12px; }
.avatar-circle { width: 38px; height: 38px; background: var(--blue); color: white; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 15px; }

.dashboard-viewport { padding: 30px; flex: 1; }

.alert { padding: 15px 20px; border-radius: 8px; margin-bottom: 25px; font-size: 14px; font-weight: 500; border-left: 4px solid transparent; }
.alert-success { background: #e8f5e9; color: var(--success); border-left-color: var(--success); }
.alert-danger { background: #ffebee; color: var(--danger); border-left-color: var(--danger); }
.alert-info { background: #e3f2fd; color: #0d47a1; border-left-color: #1e88e5; }

.metrics-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 20px; margin-bottom: 25px; }
.metric-card { background: white; padding: 20px; border-radius: 10px; border: 1px solid var(--border); }
.metric-card p { font-size: 12px; color: var(--text-muted); font-weight: 600; text-transform: uppercase; margin-bottom: 6px; }
.metric-card h2 { font-size: 26px; font-weight: 700; color: var(--ink); }

.layout-row { display: grid; grid-template-columns: 2fr 1fr; gap: 25px; margin-bottom: 25px; }
.panel-card { background: white; border-radius: 12px; border: 1px solid var(--border); padding: 22px; }
.panel-title { font-size: 15px; font-weight: 700; color: var(--blue); margin-bottom: 18px; display: flex; justify-content: space-between; align-items: center; }

.ops-flex { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }
.op-box { background: #f8fafc; border: 1px solid var(--border); padding: 15px; border-radius: 8px; }
.op-box label { font-size: 11px; font-weight: 700; color: var(--text-muted); text-transform: uppercase; display: block; margin-bottom: 6px; }
.op-box input[type="text"] { width: 100%; padding: 8px 10px; border: 1px solid var(--border); border-radius: 4px; font-size: 13px; outline: none; margin-bottom: 8px; }

.btn { width: 100%; padding: 9px; border: none; border-radius: 4px; font-size: 12px; font-weight: 600; cursor: pointer; text-align: center; text-decoration: none; display: inline-block; transition: background 0.15s; }
.btn-primary { background: var(--blue); color: white; }
.btn-primary:hover { background: #008fc4; }
.btn-danger { background: var(--danger); color: white; }
.btn-danger:hover { background: #a51b1b; }
.btn-success { background: var(--success); color: white; }
.btn-success:hover { background: #215824; }

.progress-container { margin-bottom: 14px; }
.progress-info { display: flex; justify-content: space-between; font-size: 12px; font-weight: 600; margin-bottom: 4px; }
.progress-bar-bg { width: 100%; height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; }
.progress-bar-fill { height: 100%; background: var(--blue); border-radius: 4px; }

.data-table { width: 100%; border-collapse: collapse; }
.data-table th { padding: 10px 12px; background: #f8fafc; color: var(--text-muted); font-size: 11px; font-weight: 700; text-transform: uppercase; border-bottom: 2px solid var(--border); text-align: left; }
.data-table td { padding: 12px; border-bottom: 1px solid var(--border); font-size: 13px; color: var(--text-dark); }

.quick-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
.quick-action-link { background: #f8fafc; border: 1px solid var(--border); padding: 12px; text-align: center; border-radius: 6px; text-decoration: none; color: var(--blue-dark); font-weight: 600; font-size: 12px; }
.quick-action-link:hover { background: #f1f5f9; }

.status-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px dashed var(--border); font-size: 13px; }
.status-row:last-child { border: none; }
.status-row span { font-weight: 600; }
.filter-bar { display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end; margin-bottom:20px; padding:16px; background:#fff; border:1px solid var(--border); border-radius:12px; }
.filter-field { min-width:220px; flex:1; }
.filter-field label { display:block; margin-bottom:6px; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase; }
.filter-field select { width:100%; height:40px; border:1px solid var(--border); border-radius:7px; padding:0 10px; background:#f8fafc; color:var(--ink); outline:none; }
.mini-stat-grid { display:grid; grid-template-columns: repeat(4, minmax(160px, 1fr)); gap:16px; margin-bottom:20px; }
.notice-card { display:flex; justify-content:space-between; gap:16px; padding:18px; border-radius:10px; border:2px solid #e2e8f0; margin-bottom:12px; background:#fff; }
.notice-card.pending { background:#fffbea; border-color:#facc15; }
.notice-card.review { background:#eff6ff; border-color:#60a5fa; }
.notice-card.resolved { background:#f0fdf4; border-color:#22c55e; }
.notice-card.escalated { background:#fef2f2; border-color:#ef4444; }
.status-pill { display:inline-flex; align-items:center; border-radius:999px; padding:5px 10px; font-size:11px; font-weight:800; text-transform:uppercase; }
.status-pill.pending { background:#facc15; color:#713f12; }
.status-pill.review { background:#3b82f6; color:#fff; }
.status-pill.resolved { background:#22c55e; color:#fff; }
.status-pill.escalated { background:#ef4444; color:#fff; }
@media (max-width: 760px) {
    body { display:block; }
    .menu-toggle { display:inline-flex; align-items:center; justify-content:center; }
    .sidebar { transform:translateX(-100%); transition:transform .2s ease; width:260px; }
    body.sidebar-open .sidebar { transform:translateX(0); }
    .main-wrapper { margin-left:0; width:100%; }
    .top-nav { position:sticky; top:0; z-index:90; padding:12px 14px; gap:12px; }
    .top-nav h1 { font-size:15px; line-height:1.3; }
    .dashboard-viewport { padding:14px; }
    .metrics-grid, .mini-stat-grid, .layout-row, .ops-flex, .quick-grid { grid-template-columns:1fr; }
    .notice-card { flex-direction:column; }
}
</style>
</head>
<body>

<!-- SIDEBAR NAVIGATION PANEL FRAMEWORK -->
<div class="sidebar">
    <div class="logo-area">
        <img src="images/logo.jpg" alt="University Crest">
        <h2>Maseno University</h2>
        <p>eCampus Registration Center</p>
    </div>
    <div class="menu-wrapper">
        <ul class="menu-list">
            <li><a href="?" class="<?= empty($_GET['page'])?'active':'' ?>">Dashboard Home</a></li>
            <?php
                $student_mgmt_active = ($_GET['page']??'') === 'student_mgmt';
                $current_student_sub = $_GET['sub'] ?? 'dashboard';
            ?>
            <li class="menu-parent <?= $student_mgmt_active ? 'open' : '' ?>">
                <a href="?page=student_mgmt&sub=dashboard" class="<?= $student_mgmt_active ? 'active' : '' ?>">Student Management</a>
                <ul class="submenu">
                    <li><a href="?page=student_mgmt&sub=dashboard" class="<?= ($student_mgmt_active && $current_student_sub === 'dashboard') ? 'active' : '' ?>">Dashboard</a></li>
                    <li><a href="?page=student_mgmt&sub=add" class="<?= ($student_mgmt_active && $current_student_sub === 'add') ? 'active' : '' ?>">Add Student</a></li>
                    <li><a href="?page=student_mgmt&sub=view" class="<?= ($student_mgmt_active && $current_student_sub === 'view') ? 'active' : '' ?>">View Students</a></li>
                    <li><a href="?page=student_mgmt&sub=fees" class="<?= ($student_mgmt_active && $current_student_sub === 'fees') ? 'active' : '' ?>">Student Fees</a></li>
                    <li><a href="?page=student_mgmt&sub=modules" class="<?= ($student_mgmt_active && $current_student_sub === 'modules') ? 'active' : '' ?>">Module Registration</a></li>
                    <li><a href="?page=student_mgmt&sub=bulk_import" class="<?= ($student_mgmt_active && $current_student_sub === 'bulk_import') ? 'active' : '' ?>">Bulk Import</a></li>
                </ul>
            </li>
            <li><a href="?page=registrations" class="<?= ($_GET['page']??'')=='registrations'?'active':'' ?>">Registration Workspaces</a></li>
            <li><a href="?page=registration_edits" class="<?= ($_GET['page']??'')=='registration_edits'?'active':'' ?>">Registration Edit Requests</a></li>
            <li><a href="?page=course_registry" class="<?= ($_GET['page']??'')=='course_registry'?'active':'' ?>">Course Registry Logs</a></li>
            <li><a href="?page=units" class="<?= ($_GET['page']??'')=='units'?'active':'' ?>">Unit Tracking Reports</a></li>
            <?php
                $academic_sections = ['schools','programmes','departments','hod','units','lecturers','allocation'];
                $academic_active = ($_GET['page']??'') === 'academic_controls' || in_array(($_GET['section']??''), $academic_sections, true);
                $current_academic_section = $_GET['section'] ?? 'schools';
            ?>
            <!-- Restricted Visibility: Only visible to Administrator ID 7 -->
            <?php if ($admin_id === 7): ?>
                <li class="menu-parent <?= $academic_active ? 'open' : '' ?>">
                    <a href="?page=academic_controls&section=schools" class="<?= $academic_active ? 'active' : '' ?>">Academic Controls</a>
                    <ul class="submenu">
                        <li><a href="?page=academic_controls&section=schools" class="<?= $current_academic_section === 'schools' ? 'active' : '' ?>">Schools</a></li>
                        <li><a href="?page=academic_controls&section=programmes" class="<?= $current_academic_section === 'programmes' ? 'active' : '' ?>">Programmes</a></li>
                        <li><a href="?page=academic_controls&section=departments" class="<?= $current_academic_section === 'departments' ? 'active' : '' ?>">Departments</a></li>
                        <li><a href="?page=academic_controls&section=hod" class="<?= $current_academic_section === 'hod' ? 'active' : '' ?>">HOD Assignment</a></li>
                        <li><a href="?page=academic_controls&section=units" class="<?= $current_academic_section === 'units' ? 'active' : '' ?>">Units</a></li>
                        <li><a href="?page=academic_controls&section=lecturers" class="<?= $current_academic_section === 'lecturers' ? 'active' : '' ?>">Lecturer Assignment</a></li>
                        <li><a href="?page=academic_controls&section=allocation" class="<?= $current_academic_section === 'allocation' ? 'active' : '' ?>">Unit Allocation</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if ($is_system_authority): ?>
                <?php $missing_pages = ['missing_marks','missing_mark_notifications','lecturer_missing_mark_actions','hod_missing_mark_actions']; ?>
                <li class="menu-parent">
                    <a href="?page=missing_marks" class="<?= in_array(($_GET['page']??''), $missing_pages, true)?'active':'' ?>">Missing Mark</a>
                    <ul class="submenu">
                        <li><a href="?page=missing_marks" class="<?= ($_GET['page']??'')=='missing_marks'?'active':'' ?>">Overview</a></li>
                        <li><a href="?page=missing_mark_notifications" class="<?= ($_GET['page']??'')=='missing_mark_notifications'?'active':'' ?>">Notifications</a></li>
                        <li><a href="?page=lecturer_missing_mark_actions" class="<?= ($_GET['page']??'')=='lecturer_missing_mark_actions'?'active':'' ?>">Lecturer Actions</a></li>
                        <li><a href="?page=hod_missing_mark_actions" class="<?= ($_GET['page']??'')=='hod_missing_mark_actions'?'active':'' ?>">HoD Actions</a></li>
                    </ul>
                </li>
            <?php endif; ?>
            <?php if ($can_view_financial_tabs): ?>
                <li><a href="?page=fees" class="<?= ($_GET['page']??'')=='fees'?'active':'' ?>">Fee Balances Update</a></li>
            <?php endif; ?>
            <li><a href="?page=update_student" class="<?= ($_GET['page']??'')=='update_student'?'active':'' ?>">Update Student Details</a></li>
            <li><a href="?page=unit_stats" class="<?= ($_GET['page']??'')=='unit_stats'?'active':'' ?>">Enrollment Aggregates</a></li>
        </ul>
    </div>
    <div class="sidebar-footer">
        <a href="logout.php" class="logout-system">Logout System</a>
    </div>
</div>

<!-- MAIN VIEWPORT CONTROL PLATFORM -->
<div class="main-wrapper">
    <div class="top-nav">
        <button type="button" class="menu-toggle" id="menuToggle" aria-label="Open navigation"><span></span><span></span><span></span></button>
        <h1>Unit Registration Intelligence Dashboard</h1>
        <div class="user-profile">
            <div style="text-align: right;">
                <strong style="font-size:14px; color:var(--ink);"><?= htmlspecialchars($admin_name) ?></strong>
                <p style="font-size:11px; color:var(--text-muted); font-weight:600;">ACTIVE SESSION</p>
            </div>
            <div class="avatar-circle"><?= strtoupper(substr($admin_name,0,1)) ?></div>
        </div>
    </div>

    <div class="dashboard-viewport">
        <?php if(!empty($action_msg)) { echo $action_msg; } ?>

        <?php 
        $page = $_GET['page'] ?? '';
        if(empty($page)): 
        ?>
        
        <!-- ROW 1: CORE STATISTICAL COUNTERS -->
        <div class="metrics-grid">
            <div class="metric-card" style="border-top: 4px solid var(--ink);">
                <p>Total Active Students</p>
                <h2><?= number_format($total_students) ?></h2>
            </div>
            <div class="metric-card" style="border-top: 4px solid var(--blue);">
                <p>Registered Students</p>
                <h2><?= number_format($registered_students) ?></h2>
            </div>
            <div class="metric-card" style="border-top: 4px solid var(--warning);">
                <p>Pending Registration</p>
                <h2><?= number_format($pending_students) ?></h2>
            </div>
            <div class="metric-card" style="border-top: 4px solid var(--success);">
                <p>Registration Progress</p>
                <h2><?= $registration_percentage ?>%</h2>
            </div>
        </div>

        <!-- ROW 2: CONTROL ENGINE UTILITIES -->
        <div class="panel-card" style="margin-bottom:25px;">
            <div class="panel-title">Registration Deployment Controller</div>
            <div class="ops-flex">
                <div class="op-box" style="display:flex; flex-direction:column; justify-content:space-between; grid-column: span 2;">
                    <div>
                        <label>Portal Management Engine Switch</label>
                        <div style="font-size:13px; font-weight:700; color:<?= ($portal_is_open === 1)?'var(--success)':'var(--danger)' ?>; margin-bottom:12px; display:flex; align-items:center; gap:5px;">
                            <span style="width:8px; height:8px; background:<?= ($portal_is_open === 1)?'var(--success)':'var(--danger)' ?>; border-radius:50%; display:inline-block;"></span> 
                            <?= ($portal_is_open === 1) ? 'System Mode: Open (Students Can Register)' : 'System Mode: Locked (Registration Blocked)' ?>
                        </div>
                    </div>
                    <form method="POST" style="display:flex; gap:8px;">
                        <input type="hidden" name="dashboard_action" value="toggle_status">
                        <button type="submit" name="status_value" value="1" class="btn btn-success" <?= ($portal_is_open===1)?'disabled style="opacity:0.5;"':'' ?>>Open Portal</button>
                        <button type="submit" name="status_value" value="0" class="btn btn-danger" <?= ($portal_is_open===0)?'disabled style="opacity:0.5;"':'' ?>>Close Portal</button>
                    </form>
                </div>

                <div class="op-box">
                    <form method="POST">
                        <input type="hidden" name="dashboard_action" value="send_notification">
                        <label>Send System Notification</label>
                        <input type="text" name="notice_message" placeholder="Type notice to missing students..." required>
                        <button type="submit" class="btn btn-primary">Send Notification</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- ROW 3: DYNAMIC SCHOOL SUMMARY METRICS FROM REAL RECORDS -->
        <div class="layout-row">
            <div class="panel-card">
                <div class="panel-title">Dynamic School Summary Metrics</div>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Faculty Cluster</th>
                            <th>Total Students</th>
                            <th>Registered</th>
                            <th>Pending</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($faculty_data)): ?>
                            <tr><td colspan="4" style="text-align:center; color:var(--text-muted);">No active faculty module registration sequences detected.</td></tr>
                        <?php else: ?>
                            <?php foreach($faculty_data as $code => $metrics): ?>
                                <tr>
                                    <td><strong><?= $metrics['name'] ?></strong></td>
                                    <td><?= number_format($metrics['total']) ?></td>
                                    <td style="color:var(--success); font-weight:600;"><?= number_format($metrics['registered']) ?></td>
                                    <td style="color:var(--warning); font-weight:600;"><?= number_format($metrics['pending']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="panel-card">
                <div class="panel-title">Registration Progress Chart</div>
                <?php if(empty($faculty_data)): ?>
                    <p style="font-size:12px; color:var(--text-muted);">No progression data parameters found.</p>
                <?php else: ?>
                    <?php foreach($faculty_data as $code => $metrics): ?>
                        <div class="progress-container">
                            <div class="progress-info"><span><?= htmlspecialchars($code) ?> Profile</span><span><?= $metrics['percentage'] ?>%</span></div>
                            <div class="progress-bar-bg"><div class="progress-bar-fill" style="width: <?= $metrics['percentage'] ?>%;"></div></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- ROW 4: TASK HUBS & EXECUTION RECORDS -->
        <div class="layout-row">
            <div class="panel-card">
                <div class="panel-title">Quick Tasks Links Hub</div>
                <div class="quick-grid">
                    <a href="?page=registrations" class="quick-action-link">Register Student</a>
                    <a href="?page=course_registry" class="quick-action-link">Add Unit/Module</a>
                    <a href="?page=unit_stats" class="quick-action-link">Generate Report</a>
                    <a href="?action=export_stats" class="quick-action-link" style="background:#edf7ed; color:var(--success);">Export CSV Logs</a>
                    <a href="?" class="quick-action-link">Create Semester</a>
                    <a href="?" class="quick-action-link">Manage Schools</a>
                </div>
            </div>

            <div class="panel-card">
                <div class="panel-title">Live Execution Logs</div>
                <div style="display:flex; flex-direction:column; gap:10px;">
                    <div style="font-size:12px; border-bottom:1px solid var(--border); padding-bottom:5px;">
                        <span style="color:var(--text-muted); font-weight:600;">10:15 AM</span> - <strong>Nelson</strong> 
                        <span style="color:var(--success); font-weight:500;">Saved Module Contexts</span>
                    </div>
                    <div style="font-size:12px; border-bottom:1px solid var(--border); padding-bottom:5px;">
                        <span style="color:var(--text-muted); font-weight:600;">10:20 AM</span> - <strong>Sally</strong> 
                        <span style="color:var(--warning); font-weight:500;">Shifted Active Deadline</span>
                    </div>
                    <div style="font-size:12px;">
                        <span style="color:var(--text-muted); font-weight:600;">10:30 AM</span> - <strong>Richard</strong> 
                        <span style="color:var(--ink); font-weight:500;">Approved Financial Statement</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- ROW 5: ENVIRONMENT AND STATUS MONITORS -->
        <div class="layout-row">
            <div class="panel-card">
                <div class="panel-title">Staff Privilege Security Mappings</div>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>User Profile</th>
                            <th>Role Status Mapping</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr><td><strong>Nelson</strong></td><td><span style="color:var(--blue); font-weight:600;">Super Administrator</span></td></tr>
                        <tr><td><strong>Sally</strong></td><td><span style="color:var(--ink); font-weight:600;">Academic Registrar</span></td></tr>
                        <tr><td><strong>Richard</strong></td><td><span style="color:var(--success); font-weight:600;">Finance Officer</span></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="panel-card" style="display:flex; flex-direction:column; justify-content:space-between;">
                <div>
                    <div class="panel-title">Core Environment Topology Health</div>
                    <div class="status-row">Database Engine: <span style="color:var(--success);">ONLINE (Connected)</span></div>
                    <div class="status-row">Portal Engine Lock: <span><?= ($portal_is_open === 1) ? 'OPEN' : 'LOCKED' ?></span></div>
                    <div class="status-row">Offered Modules Counts: <span><?= $total_units_offered ?> Units Active</span></div>
                </div>
            </div>
        </div>

        <?php 
        else:
            // Workspaces Router Rendering Engine via Frame Views
            if($page == 'student_mgmt'){
                $sub = preg_replace('/[^a-z_]/', '', $_GET['sub'] ?? 'dashboard');
                echo '<iframe src="student_management.php?embed=1&sub=' . htmlspecialchars($sub) . '" style="width:100%; height:1100px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'registrations'){
                echo '<iframe src="registration_dashboard.php" style="width:100%; height:900px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'registration_edits'){
                echo '<iframe src="current_registration_edit_requests.php?embedded=1" style="width:100%; height:950px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'course_registry'){
                echo '<iframe src="course_registry.php" style="width:100%; height:1000px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'units'){
                echo '<iframe src="unit_registrations.php" style="width:100%; height:900px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'update_student'){
                $search_adm = trim($_REQUEST['adm_no'] ?? $_POST['admission_no'] ?? '');
                $selected_detail = $_POST['detail_type'] ?? 'id';

                $student_in_student = null;
                $student_in_student_new = null;

                if (!empty($search_adm)) {
                    $st1 = $conn->prepare("SELECT admission_no, name, id, telephone, programme FROM student WHERE admission_no = ? LIMIT 1");
                    if ($st1) {
                        $st1->bind_param("s", $search_adm);
                        $st1->execute();
                        $student_in_student = $st1->get_result()->fetch_assoc();
                        $st1->close();
                    }

                    $st2 = $conn->prepare("SELECT admission_no, name, id_passport, telephone, programme FROM student_new WHERE admission_no = ? LIMIT 1");
                    if ($st2) {
                        $st2->bind_param("s", $search_adm);
                        $st2->execute();
                        $student_in_student_new = $st2->get_result()->fetch_assoc();
                        $st2->close();
                    }
                }
                ?>
                <div class="panel-card" style="margin-bottom:25px;">
                    <div class="panel-title">
                        <span>Student Detail Management Console</span>
                        <span style="font-size:12px; font-weight:500; color:var(--text-muted);">Updates records across <code>student</code> &amp; <code>student_new</code> tables</span>
                    </div>

                    <!-- STEP 1: ADMISSION NUMBER SEARCH / LOOKUP -->
                    <form method="GET" style="display:flex; gap:12px; align-items:flex-end; margin-bottom:25px; background:#f8fafc; padding:18px; border-radius:10px; border:1px solid var(--border);">
                        <input type="hidden" name="page" value="update_student">
                        <div style="flex:1;">
                            <label style="display:block; margin-bottom:6px; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Admission Number Lookup</label>
                            <input type="text" name="adm_no" value="<?= htmlspecialchars($search_adm) ?>" placeholder="Enter admission number (e.g. EL/ARM/00230/2012)" required style="width:100%; padding:10px 12px; border:1px solid var(--border); border-radius:6px; font-size:14px; outline:none;">
                        </div>
                        <button type="submit" class="btn btn-primary" style="width:auto; padding:10px 24px; font-size:13px;">🔍 Lookup Student</button>
                        <?php if (!empty($search_adm)): ?>
                            <a href="?page=update_student" class="btn" style="width:auto; padding:10px 18px; font-size:13px; background:#e2e8f0; color:#334155;">Clear</a>
                        <?php endif; ?>
                    </form>

                    <?php if (!empty($search_adm)): ?>
                        <?php if (!$student_in_student && !$student_in_student_new): ?>
                            <div class="alert alert-danger">
                                ⚠️ No student matching admission number <strong><?= htmlspecialchars($search_adm) ?></strong> was found in either the <code>student</code> or <code>student_new</code> database table.
                            </div>
                        <?php else: 
                            $active_name = $student_in_student_new['name'] ?? $student_in_student['name'] ?? 'N/A';
                            $active_id = $student_in_student_new['id_passport'] ?? $student_in_student['id'] ?? 'N/A';
                            $active_phone = $student_in_student_new['telephone'] ?? $student_in_student['telephone'] ?? 'N/A';
                            $active_prog = $student_in_student_new['programme'] ?? $student_in_student['programme'] ?? 'N/A';
                        ?>
                            <!-- CURRENT STUDENT BIO SUMMARY CARD -->
                            <div style="background:#fff; border:2px solid var(--blue); border-radius:10px; padding:20px; margin-bottom:25px;">
                                <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--border); padding-bottom:12px; margin-bottom:15px;">
                                    <div>
                                        <h3 style="font-size:18px; color:var(--ink); font-weight:700;"><?= htmlspecialchars($active_name) ?></h3>
                                        <p style="font-size:12px; color:var(--text-muted); font-weight:600; margin-top:2px;">Admission No: <span style="color:var(--blue);"><?= htmlspecialchars($search_adm) ?></span> | Programme: <?= htmlspecialchars($active_prog) ?></p>
                                    </div>
                                    <div style="display:flex; gap:8px;">
                                        <span class="status-pill <?= $student_in_student ? 'resolved' : 'escalated' ?>">
                                            student table: <?= $student_in_student ? 'Found' : 'Not Present' ?>
                                        </span>
                                        <span class="status-pill <?= $student_in_student_new ? 'resolved' : 'escalated' ?>">
                                            student_new table: <?= $student_in_student_new ? 'Found' : 'Not Present' ?>
                                        </span>
                                    </div>
                                </div>

                                <div style="display:grid; grid-template-columns: repeat(3, 1fr); gap:15px; font-size:13px;">
                                    <div style="background:#f8fafc; padding:12px; border-radius:6px; border:1px solid var(--border);">
                                        <span style="display:block; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Current ID / Passport</span>
                                        <strong style="font-size:15px; color:var(--ink);"><?= htmlspecialchars($active_id) ?></strong>
                                    </div>
                                    <div style="background:#f8fafc; padding:12px; border-radius:6px; border:1px solid var(--border);">
                                        <span style="display:block; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Current Student Name</span>
                                        <strong style="font-size:15px; color:var(--ink);"><?= htmlspecialchars($active_name) ?></strong>
                                    </div>
                                    <div style="background:#f8fafc; padding:12px; border-radius:6px; border:1px solid var(--border);">
                                        <span style="display:block; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Current Phone Number</span>
                                        <strong style="font-size:15px; color:var(--ink);"><?= htmlspecialchars($active_phone) ?></strong>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- STEP 2 & 3: FIELD SELECTION AND UPDATE FORM -->
                    <form method="POST" style="background:#fff; border:1px solid var(--border); border-radius:10px; padding:22px;">
                        <input type="hidden" name="dashboard_action" value="update_student_details">
                        <h4 style="font-size:15px; font-weight:700; color:var(--ink); margin-bottom:15px; border-bottom:1px solid var(--border); padding-bottom:10px;">
                            Select Item and Enter New Detail Value
                        </h4>

                        <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:18px; margin-bottom:20px;">
                            <div>
                                <label style="display:block; margin-bottom:6px; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Admission Number</label>
                                <input type="text" name="admission_no" value="<?= htmlspecialchars($search_adm) ?>" placeholder="Enter admission number..." required style="width:100%; padding:10px 12px; border:1px solid var(--border); border-radius:6px; font-size:13px; outline:none; font-weight:600;">
                            </div>

                            <div>
                                <label style="display:block; margin-bottom:6px; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;">Item to Update</label>
                                <select name="detail_type" id="detailTypeSelect" required style="width:100%; height:42px; border:1px solid var(--border); border-radius:6px; padding:0 12px; background:#fff; font-size:13px; font-weight:600; color:var(--ink); outline:none;">
                                    <option value="id" <?= $selected_detail === 'id' ? 'selected' : '' ?>>ID / Passport Number</option>
                                    <option value="name" <?= $selected_detail === 'name' ? 'selected' : '' ?>>Student Name</option>
                                    <option value="phone" <?= $selected_detail === 'phone' ? 'selected' : '' ?>>Phone Number</option>
                                </select>
                            </div>

                            <div>
                                <label style="display:block; margin-bottom:6px; font-size:11px; font-weight:700; color:var(--text-muted); text-transform:uppercase;" id="newValueLabel">New Value</label>
                                <input type="text" name="new_value" id="newValueInput" placeholder="Enter new ID or Passport number..." required style="width:100%; padding:10px 12px; border:1px solid var(--border); border-radius:6px; font-size:13px; outline:none;">
                            </div>
                        </div>

                        <div style="display:flex; justify-content:flex-end;">
                            <button type="submit" class="btn btn-success" style="width:auto; padding:12px 30px; font-size:14px; font-weight:700;">
                                💾 Submit &amp; Update Details
                            </button>
                        </div>
                    </form>
                </div>

                <script>
                const detailSelect = document.getElementById('detailTypeSelect');
                const valueLabel = document.getElementById('newValueLabel');
                const valueInput = document.getElementById('newValueInput');

                function updateFormLabels() {
                    if (!detailSelect || !valueLabel || !valueInput) return;
                    const val = detailSelect.value;
                    if (val === 'id') {
                        valueLabel.innerText = 'New ID / Passport Number';
                        valueInput.placeholder = 'Enter new ID or Passport number...';
                    } else if (val === 'name') {
                        valueLabel.innerText = 'New Student Name';
                        valueInput.placeholder = 'Enter new full name...';
                    } else if (val === 'phone') {
                        valueLabel.innerText = 'New Phone Number';
                        valueInput.placeholder = 'Enter new phone number (e.g. 0712345678)...';
                    }
                }

                detailSelect?.addEventListener('change', updateFormLabels);
                updateFormLabels();
                </script>
                <?php
            }
            // Strict Backend Security Check for Direct Access Attempts
            elseif($page == 'academic_controls'){
                if ($admin_id !== 7) {
                    echo "<div class='alert alert-danger'>❌ Access Denied: Academic control interfaces are strictly restricted to authorized profiles.</div>";
                } else {
                    $section = preg_replace('/[^a-z_]/', '', $_GET['section'] ?? 'schools');
                    echo '<iframe src="admin_academic_controls.php?embed=1&section=' . htmlspecialchars($section) . '" style="width:100%; height:1000px; border:none; border-radius:12px; background:white;"></iframe>';
                }
            }
            elseif(in_array($page, ['missing_marks','missing_mark_notifications','lecturer_missing_mark_actions','hod_missing_mark_actions'], true) && !$is_system_authority){
                echo "<div class='alert alert-danger'>Access Denied: Missing Mark administration is restricted to Sally and Nelson.</div>";
            }
            elseif($page == 'missing_marks'){
                $selected_dept_id = intval($_GET['dept_id'] ?? 0);
                $selected_hod_id = intval($_GET['hod_id'] ?? 0);

                if ($selected_hod_id > 0) {
                    $hod_scope_stmt = $conn->prepare("SELECT dept_id FROM hods WHERE hod_id = ? LIMIT 1");
                    $hod_scope_stmt->bind_param("i", $selected_hod_id);
                    $hod_scope_stmt->execute();
                    $hod_scope = $hod_scope_stmt->get_result()->fetch_assoc();
                    if ($hod_scope) {
                        $selected_dept_id = intval($hod_scope['dept_id']);
                    }
                }

                $scope_sql = "1=1";
                if ($selected_dept_id > 0) {
                    $scope_sql = "(mmr.dept_id = $selected_dept_id OR EXISTS (
                        SELECT 1 FROM programme_module pm_scope
                        WHERE REPLACE(pm_scope.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
                          AND pm_scope.dept_id = $selected_dept_id
                    ))";
                }

                $departments = $conn->query("SELECT dept_id, dept_name FROM departments ORDER BY dept_name");
                $hod_filter_sql = "SELECT h.hod_id, h.hod_name, h.dept_id, d.dept_name FROM hods h LEFT JOIN departments d ON d.dept_id = h.dept_id";
                if ($selected_dept_id > 0) {
                    $hod_filter_sql .= " WHERE h.dept_id = $selected_dept_id";
                }
                $hod_filter_sql .= " ORDER BY d.dept_name, h.hod_name";
                $hods_for_filter = $conn->query($hod_filter_sql);

                $missing_metrics = [
                    'total' => 0,
                    'pending' => 0,
                    'review' => 0,
                    'resolved' => 0,
                    'escalated' => 0,
                    'departments' => 0
                ];
                $metric_res = $conn->query("
                    SELECT
                        COUNT(*) AS total,
                        SUM(CASE WHEN LOWER(status) = 'pending' THEN 1 ELSE 0 END) AS pending_count,
                        SUM(CASE WHEN LOWER(status) = 'under review' THEN 1 ELSE 0 END) AS review_count,
                        SUM(CASE WHEN LOWER(status) IN ('approved','resolved') THEN 1 ELSE 0 END) AS resolved_count,
                        SUM(CASE WHEN LOWER(status) = 'escalated' THEN 1 ELSE 0 END) AS escalated_count,
                        COUNT(DISTINCT COALESCE(mmr.dept_id, pm_metric.dept_id)) AS dept_count
                    FROM missing_marks_requests mmr
                    LEFT JOIN programme_module pm_metric
                        ON REPLACE(pm_metric.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
                    WHERE $scope_sql
                ");
                if ($metric_res) {
                    $metric_row = $metric_res->fetch_assoc();
                    $missing_metrics['total'] = intval($metric_row['total'] ?? 0);
                    $missing_metrics['pending'] = intval($metric_row['pending_count'] ?? 0);
                    $missing_metrics['review'] = intval($metric_row['review_count'] ?? 0);
                    $missing_metrics['resolved'] = intval($metric_row['resolved_count'] ?? 0);
                    $missing_metrics['escalated'] = intval($metric_row['escalated_count'] ?? 0);
                    $missing_metrics['departments'] = intval($metric_row['dept_count'] ?? 0);
                }

                $resolution_rate = $missing_metrics['total'] > 0
                    ? round(($missing_metrics['resolved'] / $missing_metrics['total']) * 100)
                    : 0;

                $notification_res = $conn->query("
                    SELECT
                        mmr.*,
                        COALESCE(sn.name, mmr.admission_no) AS student_name,
                        COALESCE(d.dept_name, 'Unmapped Department') AS dept_name,
                        COALESCE(h.hod_name, 'No HoD assigned') AS hod_name,
                        COALESCE(cf.facilitator_name, 'Not assigned') AS lecturer_name
                    FROM missing_marks_requests mmr
                    LEFT JOIN student_new sn ON sn.admission_no = mmr.admission_no
                    LEFT JOIN programme_module pm ON REPLACE(pm.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
                    LEFT JOIN departments d ON d.dept_id = COALESCE(mmr.dept_id, pm.dept_id)
                    LEFT JOIN hods h ON h.dept_id = d.dept_id AND h.status = 1
                    LEFT JOIN (
                        SELECT
                            REPLACE(COALESCE(NULLIF(TRIM(module_code), ''), NULLIF(TRIM(sem_code), '')), ' ', '') AS clean_module_code,
                            MIN(facilitator_name) AS facilitator_name
                        FROM course_facilitators
                        GROUP BY REPLACE(COALESCE(NULLIF(TRIM(module_code), ''), NULLIF(TRIM(sem_code), '')), ' ', '')
                    ) cf ON cf.clean_module_code = REPLACE(mmr.unit_code, ' ', '')
                    WHERE $scope_sql
                    ORDER BY FIELD(LOWER(mmr.status), 'escalated', 'pending', 'under review', 'approved', 'rejected'), mmr.created_at DESC
                    LIMIT 12
                ");

                $hod_dept_res = $conn->query("
                    SELECT
                        d.dept_id,
                        d.dept_name,
                        COALESCE(h.hod_name, 'No HoD assigned') AS hod_name,
                        COUNT(mmr.id) AS total_requests,
                        SUM(CASE WHEN LOWER(mmr.status) <> 'approved' THEN 1 ELSE 0 END) AS open_requests
                    FROM departments d
                    LEFT JOIN hods h ON h.dept_id = d.dept_id AND h.status = 1
                    LEFT JOIN missing_marks_requests mmr ON (
                        mmr.dept_id = d.dept_id
                        OR EXISTS (
                            SELECT 1 FROM programme_module pm_hod
                            WHERE REPLACE(pm_hod.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
                              AND pm_hod.dept_id = d.dept_id
                        )
                    )
                    " . ($selected_dept_id > 0 ? "WHERE d.dept_id = $selected_dept_id" : "") . "
                    GROUP BY d.dept_id, d.dept_name, h.hod_name
                    ORDER BY open_requests DESC, d.dept_name
                    LIMIT 12
                ");
                ?>
                <form class="filter-bar" method="get">
                    <input type="hidden" name="page" value="missing_marks">
                    <div class="filter-field">
                        <label>Department</label>
                        <select name="dept_id">
                            <option value="0">All departments</option>
                            <?php if ($departments): while ($dept = $departments->fetch_assoc()): ?>
                                <option value="<?= intval($dept['dept_id']) ?>" <?= $selected_dept_id === intval($dept['dept_id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($dept['dept_name']) ?>
                                </option>
                            <?php endwhile; endif; ?>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>HoD</label>
                        <select name="hod_id">
                            <option value="0">All HoDs</option>
                            <?php if ($hods_for_filter): while ($hod = $hods_for_filter->fetch_assoc()): ?>
                                <option value="<?= intval($hod['hod_id']) ?>" <?= $selected_hod_id === intval($hod['hod_id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($hod['hod_name'] . ' - ' . ($hod['dept_name'] ?? 'Department')) ?>
                                </option>
                            <?php endwhile; endif; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:auto; min-width:120px;">Filter</button>
                    <a href="?page=missing_marks" class="btn" style="width:auto; min-width:100px; background:#f1f5f9; color:#334155;">Reset</a>
                </form>

                <div class="mini-stat-grid">
                    <div class="metric-card"><p>Total Requests</p><h2><?= number_format($missing_metrics['total']) ?></h2></div>
                    <div class="metric-card"><p>Total Departments</p><h2><?= number_format($missing_metrics['departments']) ?></h2></div>
                    <div class="metric-card"><p>Escalated</p><h2><?= number_format($missing_metrics['escalated']) ?></h2></div>
                    <div class="metric-card"><p>Resolution Rate</p><h2><?= $resolution_rate ?>%</h2></div>
                </div>

                <div class="layout-row">
                    <div class="panel-card">
                        <div class="panel-title">System Notifications</div>
                        <?php if (!$notification_res || $notification_res->num_rows === 0): ?>
                            <div style="padding:25px; text-align:center; color:var(--text-muted);">No missing mark notifications match the selected filter.</div>
                        <?php else: ?>
                            <?php while ($notice = $notification_res->fetch_assoc()):
                                $status = strtolower(trim($notice['status'] ?? 'pending'));
                                $card_class = $status === 'approved' ? 'resolved' : ($status === 'under review' ? 'review' : ($status === 'escalated' ? 'escalated' : 'pending'));
                                $pill_label = $status === 'approved' ? 'Resolved' : $status;
                            ?>
                                <div class="notice-card <?= $card_class ?>">
                                    <div>
                                        <h3 style="font-size:15px; margin-bottom:7px; color:var(--ink);">
                                            <?= htmlspecialchars($notice['student_name']) ?> - <?= htmlspecialchars($notice['unit_code']) ?>
                                        </h3>
                                        <p style="font-size:13px; color:var(--text-muted); line-height:1.6;">
                                            <?= htmlspecialchars($notice['dept_name']) ?> | HoD: <?= htmlspecialchars($notice['hod_name']) ?><br>
                                            Lecturer: <?= htmlspecialchars($notice['lecturer_name']) ?> | Submitted <?= htmlspecialchars(date('D, d M Y H:i', strtotime($notice['created_at']))) ?>
                                        </p>
                                    </div>
                                    <span class="status-pill <?= $card_class ?>"><?= htmlspecialchars($pill_label) ?></span>
                                </div>
                            <?php endwhile; ?>
                        <?php endif; ?>
                    </div>

                    <div class="panel-card">
                        <div class="panel-title">HoD By Department</div>
                        <table class="data-table">
                            <thead><tr><th>Department</th><th>HoD</th><th>Open</th></tr></thead>
                            <tbody>
                                <?php if (!$hod_dept_res || $hod_dept_res->num_rows === 0): ?>
                                    <tr><td colspan="3" style="text-align:center; color:var(--text-muted);">No department HoD mapping found.</td></tr>
                                <?php else: ?>
                                    <?php while ($dept_row = $hod_dept_res->fetch_assoc()): ?>
                                        <tr>
                                            <td><strong><?= htmlspecialchars($dept_row['dept_name']) ?></strong></td>
                                            <td><?= htmlspecialchars($dept_row['hod_name']) ?></td>
                                            <td><span style="color:var(--warning); font-weight:700;"><?= number_format(intval($dept_row['open_requests'] ?? 0)) ?></span></td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php
            }
            elseif($page == 'missing_mark_notifications'){
                echo '<iframe src="missing%20marks/lecturer_notifications.php" style="width:100%; height:900px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'lecturer_missing_mark_actions'){
                echo '<iframe src="missing%20marks/lecturer_notifications.php" style="width:100%; height:900px; border:none; border-radius:12px; background:white;"></iframe>';
            }
            elseif($page == 'hod_missing_mark_actions'){
                ?>
                <div class="panel-card">
                    <div class="panel-title">HoD Missing Mark Action Logs</div>
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>HoD</th>
                                <th>Student</th>
                                <th>Unit</th>
                                <th>Status Change</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $log_table_check = $conn->query("SHOW TABLES LIKE 'status_logs'");
                            if (!$log_table_check || $log_table_check->num_rows === 0) {
                                echo "<tr><td colspan='6' style='text-align:center; color:var(--text-muted);'>No HoD status logs have been created yet.</td></tr>";
                            } else {
                                $hod_logs = $conn->query("
                                    SELECT
                                        sl.*,
                                        mmr.admission_no,
                                        mmr.unit_code,
                                        COALESCE(sn.name, mmr.admission_no) AS student_name
                                    FROM status_logs sl
                                    LEFT JOIN missing_marks_requests mmr ON mmr.id = sl.request_id
                                    LEFT JOIN student_new sn ON sn.admission_no = mmr.admission_no
                                    WHERE sl.actor_type = 'hod'
                                    ORDER BY sl.created_at DESC
                                    LIMIT 100
                                ");
                                if (!$hod_logs || $hod_logs->num_rows === 0) {
                                    echo "<tr><td colspan='6' style='text-align:center; color:var(--text-muted);'>No HoD status actions found.</td></tr>";
                                } else {
                                    while ($log = $hod_logs->fetch_assoc()) {
                                        echo "<tr>
                                            <td>" . htmlspecialchars(date('M d, Y H:i', strtotime($log['created_at']))) . "</td>
                                            <td><strong>" . htmlspecialchars($log['actor_name']) . "</strong></td>
                                            <td>" . htmlspecialchars($log['student_name'] ?? '-') . "</td>
                                            <td><strong>" . htmlspecialchars($log['unit_code'] ?? '-') . "</strong></td>
                                            <td>" . htmlspecialchars(($log['old_status'] ?: 'none') . ' to ' . $log['new_status']) . "</td>
                                            <td>" . htmlspecialchars($log['notes'] ?? '') . "</td>
                                        </tr>";
                                    }
                                }
                            }
                            ?>
                        </tbody>
                    </table>
                </div>
                <?php
            }
            elseif($page == 'fees'){
                if ($is_finance) {
                    echo '<iframe src="fee_update.php" style="width:100%; height:900px; border:none; border-radius:12px; background:white;"></iframe>';
                } else {
                    echo "<div class='alert alert-danger'>❌ Access Denied: Financial updating forms are restricted to authorized accounts.</div>";
                }
            }
            elseif($page == 'unit_stats'){
                $selected_semester = $_GET['semester'] ?? '';
                ?>
                <!-- ADVANCED FILTER & DATA DOWNLOAD CONSOLE -->
                <div class="filter-bar" style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 20px;">
                    <form method="GET" style="display: flex; gap: 12px; align-items: flex-end; flex: 1;">
                        <input type="hidden" name="page" value="unit_stats">
                        <div class="filter-field" style="min-width: 260px; flex: 0 1 auto;">
                            <label>Filter By Semester</label>
                            <select name="semester">
                                <option value="">All Semesters</option>
                                <option value="Sept - Dec 2011" <?= $selected_semester === 'Sept - Dec 2011' ? 'selected' : '' ?>>Sept - Dec 2011</option>
                                <option value="Jan - Apr 2012" <?= $selected_semester === 'Jan - Apr 2012' ? 'selected' : '' ?>>Jan - Apr 2012</option>
                                <option value="May - Aug 2012" <?= $selected_semester === 'May - Aug 2012' ? 'selected' : '' ?>>May - Aug 2012</option>
                                <option value="Sept - Dec 2012" <?= $selected_semester === 'Sept - Dec 2012' ? 'selected' : '' ?>>Sept - Dec 2012</option>
                                <option value="Jan - Apr 2013" <?= $selected_semester === 'Jan - Apr 2013' ? 'selected' : '' ?>>Jan - Apr 2013</option>
                                <option value="May - Aug 2013" <?= $selected_semester === 'May - Aug 2013' ? 'selected' : '' ?>>May - Aug 2013</option>
                                <option value="Sept - Dec 2013" <?= $selected_semester === 'Sept - Dec 2013' ? 'selected' : '' ?>>Sept - Dec 2013</option>
                                <option value="Jan - April 2014" <?= $selected_semester === 'Jan - April 2014' ? 'selected' : '' ?>>Jan - April 2014</option>
                                <option value="May - Aug 2014" <?= $selected_semester === 'May - Aug 2014' ? 'selected' : '' ?>>May - Aug 2014</option>
                                <option value="Sept - Dec 2014" <?= $selected_semester === 'Sept - Dec 2014' ? 'selected' : '' ?>>Sept - Dec 2014</option>
                                <option value="Jan - Apr 2015" <?= $selected_semester === 'Jan - Apr 2015' ? 'selected' : '' ?>>Jan - Apr 2015</option>
                                <option value="May - Aug 2015" <?= $selected_semester === 'May - Aug 2015' ? 'selected' : '' ?>>May - Aug 2015</option>
                                <option value="Sept - Dec 2015" <?= $selected_semester === 'Sept - Dec 2015' ? 'selected' : '' ?>>Sept - Dec 2015</option>
                                <option value="Jan - Apr 2016" <?= $selected_semester === 'Jan - Apr 2016' ? 'selected' : '' ?>>Jan - Apr 2016</option>
                                <option value="May - Aug 2016" <?= $selected_semester === 'May - Aug 2016' ? 'selected' : '' ?>>May - Aug 2016</option>
                                <option value="Sept - Dec 2016" <?= $selected_semester === 'Sept - Dec 2016' ? 'selected' : '' ?>>Sept - Dec 2016</option>
                                <option value="Jan - Apr 2017" <?= $selected_semester === 'Jan - Apr 2017' ? 'selected' : '' ?>>Jan - Apr 2017</option>
                                <option value="Sept - Dec 2017" <?= $selected_semester === 'Sept - Dec 2017' ? 'selected' : '' ?>>Sept - Dec 2017</option>
                                <option value="Jan - Apr 2018" <?= $selected_semester === 'Jan - Apr 2018' ? 'selected' : '' ?>>Jan - Apr 2018</option>
                                <option value="May - Aug 2018" <?= $selected_semester === 'May - Aug 2018' ? 'selected' : '' ?>>May - Aug 2018</option>
                                <option value="Sept - Dec 2018" <?= $selected_semester === 'Sept - Dec 2018' ? 'selected' : '' ?>>Sept - Dec 2018</option>
                                <option value="Jan - Apr 2019" <?= $selected_semester === 'Jan - Apr 2019' ? 'selected' : '' ?>>Jan - Apr 2019</option>
                                <option value="May - Aug 2019" <?= $selected_semester === 'May - Aug 2019' ? 'selected' : '' ?>>May - Aug 2019</option>
                                <option value="Sept - Dec 2019" <?= $selected_semester === 'Sept - Dec 2019' ? 'selected' : '' ?>>Sept - Dec 2019</option>
                                <option value="Jan - Apr 2020" <?= $selected_semester === 'Jan - Apr 2020' ? 'selected' : '' ?>>Jan - Apr 2020</option>
                                <option value="May - Aug 2020" <?= $selected_semester === 'May - Aug 2020' ? 'selected' : '' ?>>May - Aug 2020</option>
                                <option value="Sept - Dec 2020" <?= $selected_semester === 'Sept - Dec 2020' ? 'selected' : '' ?>>Sept - Dec 2020</option>
                                <option value="Mar - June 2021" <?= $selected_semester === 'Mar - June 2021' ? 'selected' : '' ?>>Mar - June 2021</option>
                                <option value="Jul - Nov 2021" <?= $selected_semester === 'Jul - Nov 2021' ? 'selected' : '' ?>>Jul - Nov 2021</option>
                                <option value="Jan - April 2022" <?= $selected_semester === 'Jan - April 2022' ? 'selected' : '' ?>>Jan - April 2022</option>
                                <option value="May - Aug 2022" <?= $selected_semester === 'May - Aug 2022' ? 'selected' : '' ?>>May - Aug 2022</option>
                                <option value="Sept - Dec 2022" <?= $selected_semester === 'Sept - Dec 2022' ? 'selected' : '' ?>>Sept - Dec 2022</option>
                                <option value="Jan - Apr 2023" <?= $selected_semester === 'Jan - Apr 2023' ? 'selected' : '' ?>>Jan - Apr 2023</option>
                                <option value="May - Aug 2023" <?= $selected_semester === 'May - Aug 2023' ? 'selected' : '' ?>>May - Aug 2023</option>
                                <option value="Sept - Dec 2023" <?= $selected_semester === 'Sept - Dec 2023' ? 'selected' : '' ?>>Sept - Dec 2023</option>
                                <option value="Jan - Apr 2024" <?= $selected_semester === 'Jan - Apr 2024' ? 'selected' : '' ?>>Jan - Apr 2024</option>
                                <option value="May - Aug 2024" <?= $selected_semester === 'May - Aug 2024' ? 'selected' : '' ?>>May - Aug 2024</option>
                                <option value="Sept - Dec 2024" <?= $selected_semester === 'Sept - Dec 2024' ? 'selected' : '' ?>>Sept - Dec 2024</option>
                                <option value="Jan - Apr 2025" <?= $selected_semester === 'Jan - Apr 2025' ? 'selected' : '' ?>>Jan - Apr 2025</option>
                                <option value="May - Aug 2025" <?= $selected_semester === 'May - Aug 2025' ? 'selected' : '' ?>>May - Aug 2025</option>
                                <option value="Sept - Dec 2025" <?= $selected_semester === 'Sept - Dec 2025' ? 'selected' : '' ?>>Sept - Dec 2025</option>
                                <option value="Jan - Apr 2026" <?= $selected_semester === 'Jan - Apr 2026' ? 'selected' : '' ?>>Jan - Apr 2026</option>
                                <option value="May - Aug 2026" <?= $selected_semester === 'May - Aug 2026' ? 'selected' : '' ?>>May - Aug 2026</option>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary" style="width: auto; min-width: 100px; padding: 11px 15px;">Filter</button>
                        <?php if(!empty($selected_semester)): ?>
                            <a href="?page=unit_stats" class="btn" style="width: auto; min-width: 90px; background: #f1f5f9; color: #334155; padding: 11px 15px; border: 1px solid var(--border);">All Semesters</a>
                        <?php endif; ?>
                    </form>
                    
                    <div>
                        <button onclick="downloadCSVReport()" class="btn btn-success" style="width: auto; padding: 11px 20px; display: flex; align-items: center; gap: 8px;">
                            📥 Export to CSV
                        </button>
                    </div>
                </div>

                <div class="panel-card">
                    <div class="panel-title">
                        <span>Live Course Performance Aggregations <?= !empty($selected_semester) ? '('.htmlspecialchars($selected_semester).')' : '' ?></span>
                    </div>
                    <table class="data-table" id="aggregationReportTable">
                        <thead>
                            <tr>
                                <th>Unit Code</th>
                                <th>Unit Name</th>
                                <th style="text-align:center;">Students Learning</th>
                                <th style="text-align:center;">Students Examined</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $modules_master_query = $conn->query("SELECT code, name FROM programme_module WHERE on_offer = 1 ORDER BY code ASC");

                            $all_registrations = [];
                            
                            if (!empty($selected_semester)) {
                                // 1. Map text descriptions to database start_dates
                                $semester_map = [
                                    'Sept - Dec 2011' => '2011-09-05',
                                    'Jan - Apr 2012'  => '2012-01-09',
                                    'May - Aug 2012'  => '2012-05-09',
                                    'Sept - Dec 2012' => '2012-08-27',
                                    'Jan - Apr 2013'  => '2013-01-07',
                                    'May - Aug 2013'  => '2013-04-29',
                                    'Sept - Dec 2013' => '2013-09-01',
                                    'Jan - April 2014'=> '2014-01-13',
                                    'May - Aug 2014'  => '2014-05-12',
                                    'Sept - Dec 2014' => '2014-09-08',
                                    'Jan - Apr 2015'  => '2015-01-05',
                                    'May - Aug 2015'  => '2015-05-04',
                                    'Sept - Dec 2015' => '2015-09-07',
                                    'Jan - Apr 2016'  => '2016-01-04',
                                    'May - Aug 2016'  => '2016-05-02',
                                    'Sept - Dec 2016' => '2016-08-22',
                                    'Jan - Apr 2017'  => '2017-01-09',
                                    'Sept - Dec 2017' => '2017-08-21',
                                    'Jan - Apr 2018'  => '2018-01-08',
                                    'May - Aug 2018'  => '2018-05-07',
                                    'Sept - Dec 2018' => '2018-08-27',
                                    'Jan - Apr 2019'  => '2019-01-07',
                                    'Sept - Dec 2019' => '2019-08-26',
                                    'May - Aug 2019'  => '2019-05-06',
                                    'Jan - Apr 2020'  => '2020-01-06',
                                    'May - Aug 2020'  => '2020-05-04',
                                    'Sept - Dec 2020' => '2020-10-05',
                                    'Mar - June 2021' => '2021-02-22',
                                    'Jul - Nov 2021'  => '2021-06-28',
                                    'Jan - April 2022'=> '2022-01-03',
                                    'May - Aug 2022'  => '2022-04-25',
                                    'Sept - Dec 2022' => '2022-09-05',
                                    'Jan - Apr 2023'  => '2023-01-03',
                                    'May - Aug 2023'  => '2023-05-08',
                                    'Sept - Dec 2023' => '2023-08-28',
                                    'Jan - Apr 2024'  => '2024-01-02',
                                    'May - Aug 2024'  => '2024-05-13',
                                    'Sept - Dec 2024' => '2024-09-02',
                                    'Jan - Apr 2025'  => '2025-01-06',
                                    'May - Aug 2025'  => '2025-05-05',
                                    'Sept - Dec 2025' => '2025-09-01',
                                    'Jan - Apr 2026'  => '2026-01-19',
                                    'May - Aug 2026'  => '2026-05-11'
                                ];

                                // 2. Convert text description to calendar date equivalent
                                $semester_date = isset($semester_map[$selected_semester]) ? $semester_map[$selected_semester] : $selected_semester;

                                // 3. Run statement using single parameter placeholder safely bound
                                $stmt = $conn->prepare("SELECT module_registered, module_to_be_examined FROM student_module WHERE `semester` = ?");
                                $stmt->bind_param('s', $semester_date);
                                $stmt->execute();
                                $reg_res = $stmt->get_result();
                            } else {
                                $reg_res = $conn->query("SELECT module_registered, module_to_be_examined FROM student_module");
                            }

                            while($r = $reg_res->fetch_assoc()) { $all_registrations[] = $r; }

                            while($mod = $modules_master_query->fetch_assoc()) {
                                $unit_code = trim($mod['code']);
                                $learning_count = 0; $exam_count = 0;

                                foreach($all_registrations as $reg) {
                                    $learning_array = array_filter(array_map('trim', explode('|', $reg['module_registered'] ?? '')));
                                    if (in_array($unit_code, $learning_array)) { $learning_count++; }

                                    $exam_array = array_filter(array_map('trim', explode('|', $reg['module_to_be_examined'] ?? '')));
                                    if (in_array($unit_code, $exam_array)) { $exam_count++; }
                                    elseif (in_array($unit_code, $learning_array) && empty($reg['module_to_be_examined'])) { $exam_count++; }
                                }
                                echo "<tr>
                                    <td><strong>".htmlspecialchars($unit_code)."</strong></td>
                                    <td>".htmlspecialchars($mod['name'])."</td>
                                    <td style='text-align:center; font-weight:600; color:var(--ink);'>".$learning_count."</td>
                                    <td style='text-align:center; font-weight:600; color:var(--success);'>".$exam_count."</td>
                                </tr>";
                            }
                            ?>
                        </tbody>
                    </table>
                </div>

                <!-- JAVASCRIPT LOCAL DATA EXPORT PIPELINE -->
                <script>
                function downloadCSVReport() {
                    var csvData = [];
                    var tableRows = document.querySelectorAll("#aggregationReportTable tr");
                    
                    for (var idx = 0; idx < tableRows.length; idx++) {
                        var rowPayload = [], cellsData = tableRows[idx].querySelectorAll("td, th");
                        
                        for (var cellIdx = 0; cellIdx < cellsData.length; cellIdx++) {
                            var normalizedText = cellsData[cellIdx].innerText.replace(/"/g, '""');
                            rowPayload.push('"' + normalizedText + '"');
                        }
                        csvData.push(rowPayload.join(","));        
                    }

                    var binaryBlob = new Blob([csvData.join("\n")], {type: "text/csv;charset=utf-8;"});
                    var pseudoAnchor = document.createElement("a");
                    var identifier = "<?= !empty($selected_semester) ? preg_replace('/[^A-Za-z0-9_\-]/', '_', $selected_semester) : 'All_Semesters' ?>";
                    
                    pseudoAnchor.download = "Course_Performance_Aggregations_" + identifier + ".csv";
                    pseudoAnchor.href = window.URL.createObjectURL(binaryBlob);
                    pseudoAnchor.style.display = "none";
                    document.body.appendChild(pseudoAnchor);
                    pseudoAnchor.click();
                    document.body.removeChild(pseudoAnchor);
                }
                </script>
                <?php
            }
        endif; 
        ?>
        
        <div style="text-align:center; padding:30px 0 10px 0; color:var(--text-muted); font-size:12px; font-weight:500;">
            © <?= date('Y') ?> Maseno University eLearning Platform | Administrative System Center
        </div>
    </div>
</div>

<script>
const menuToggle = document.getElementById('menuToggle');
menuToggle?.addEventListener('click', () => {
    document.body.classList.toggle('sidebar-open');
});
document.querySelectorAll('.sidebar a').forEach(link => {
    link.addEventListener('click', () => {
        if (window.matchMedia('(max-width: 760px)').matches) {
            document.body.classList.remove('sidebar-open');
        }
    });
});
</script>
</body>
</html>
