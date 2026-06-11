<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require 'db.php';

if (!isset($_SESSION['admission_no'])) {
    header("Location: login.php");
    exit();
}

$admission_no = $_SESSION['admission_no'];

/* ==========================================================================
   1. DICTIONARY LOOKUP: COMPREHENSIVE INSTITUTIONAL SEMESTER REFERENCE
   ========================================================================== */
$semesters_map = [];
$all_unique_semesters = [];

$sem_query = $conn->query("SELECT start_date, description FROM semester ORDER BY start_date DESC");
while($s_row = $sem_query->fetch_assoc()) {
    $semesters_map[$s_row['start_date']] = $s_row['description'];
    $all_unique_semesters[] = $s_row['start_date'];
}

/* ==========================================================================
   2. EXCEL EXPORT ENGINE
   ========================================================================== */
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filter_sem = $_GET['filter_semester'] ?? 'all';
    
    header("Content-Type: application/vnd.ms-excel");
    header("Content-Disposition: attachment; filename=Student_Academic_Module_Report_" . date('Y-m-d') . ".xls");
    header("Pragma: no-cache");
    header("Expires: 0");

    echo "<table border='1'>";
    echo "<tr style='background-color:#00695c; color:#ffffff; font-weight:bold;'>";
    echo "<th>No</th>";
    echo "<th>Admission No</th>";
    echo "<th>Name</th>";
    echo "<th>Programme</th>";
    echo "<th>Registered Units</th>";
    echo "<th>No. Units</th>";
    echo "<th>Semester</th>";
    echo "<th>Date Registered</th>";
    echo "</tr>";

    $query_str = "SELECT sm.*, s.name AS student_name, p.name AS programme_name 
                  FROM student_module sm
                  JOIN student_new s ON sm.admission_no = s.admission_no
                  JOIN programme p ON s.programme_id = p.id
                  WHERE sm.admission_no = ?";
    
    if ($filter_sem !== 'all') {
        $query_str .= " AND sm.semester = ?";
    }
    $query_str .= " ORDER BY sm.semester ASC, sm.date_registered ASC";

    $stmt_exp = $conn->prepare($query_str);
    if ($filter_sem !== 'all') {
        $stmt_exp->bind_param("ss", $admission_no, $filter_sem);
    } else {
        $stmt_exp->bind_param("s", $admission_no);
    }
    
    $stmt_exp->execute();
    $exp_res = $stmt_exp->get_result();
    $idx = 1;

    while ($row = $exp_res->fetch_assoc()) {
        $reg_units = array_filter(explode('|', $row['module_registered'] ?? ''));
        $units_str = implode(', ', $reg_units);
        $units_count = count($reg_units);
        
        $readable_semester = $semesters_map[$row['semester']] ?? $row['semester'];
        $formatted_date = !empty($row['date_registered']) ? date('d-M-Y H:i', strtotime($row['date_registered'])) : 'N/A';

        echo "<tr>";
        echo "<td>" . $idx++ . "</td>";
        echo "<td>" . htmlspecialchars($row['admission_no']) . "</td>";
        echo "<td>" . htmlspecialchars($row['student_name']) . "</td>";
        echo "<td>" . htmlspecialchars($row['programme_name']) . "</td>";
        echo "<td>" . htmlspecialchars($units_str) . "</td>";
        echo "<td>" . $units_count . "</td>";
        echo "<td>" . htmlspecialchars($readable_semester) . "</td>";
        echo "<td>" . htmlspecialchars($formatted_date) . "</td>";
        echo "</tr>";
    }
    echo "</table>";
    exit();
}

/* ==========================================================================
   3. STUDENT AND CONTEXT DATA DISCOVERY
   ========================================================================== */
$stmt = $conn->prepare("SELECT s.*, p.name AS programme_title FROM student_new s JOIN programme p ON s.programme_id = p.id WHERE s.admission_no=?");
$stmt->bind_param("s", $admission_no);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();

if (!$student) {
    die("Student profile records not indexed inside the system database.");
}
$programme_id = $student['programme_id'];

$stmt = $conn->prepare("SELECT fee_per_module FROM programme WHERE id=?");
$stmt->bind_param("i", $programme_id);
$stmt->execute();
$programme = $stmt->get_result()->fetch_assoc();
$fee_per_module = $programme['fee_per_module'] ?? 0;

$res = $conn->query("SELECT * FROM semester WHERE current=1 LIMIT 1");
if (!$res || $res->num_rows == 0) {
    die("Active term validation failed. No active enrollment period configuration set.");
}
$currentSemester = $res->fetch_assoc();
$semester = $currentSemester['start_date'];
$active_semester_title = $currentSemester['description'] ?? $semester;

$stmt = $conn->prepare("SELECT fee_bal FROM student_fee_bal WHERE adm_no=?");
$stmt->bind_param("s", $admission_no);
$stmt->execute();
$fee = $stmt->get_result()->fetch_assoc();
$fee_bal = $fee['fee_bal'] ?? 0;

$credit = ($fee_bal < 0) ? abs($fee_bal) : 0;
$allowed = ($fee_per_module > 0) ? floor($credit / $fee_per_module) : 0;

/* ==========================================================================
   4. SEED ACADEMIC HISTORY FOR DROPDOWNS & VISUAL CHECKS
   ========================================================================== */
$hist_check_arr = [];
$stmt_hc = $conn->prepare("SELECT module_registered, module_to_be_examined FROM student_module WHERE admission_no=?");
$stmt_hc->bind_param("s", $admission_no);
$stmt_hc->execute();
$hc_res = $stmt_hc->get_result();
while($hc_row = $hc_res->fetch_assoc()) {
    $l_c = array_filter(explode('|', $hc_row['module_registered'] ?? ''));
    $e_c = array_filter(explode('|', $hc_row['module_to_be_examined'] ?? ''));
    $hist_check_arr = array_unique(array_merge($hist_check_arr, $l_c, $e_c));
}
sort($hist_check_arr);

/* ==========================================================================
   5. SEED MASTER MODULE LOOKUP & META MATRIX
   ========================================================================== */
$stmt = $conn->prepare("SELECT code, name, year, semester FROM programme_module WHERE programme_id=?");
$stmt->bind_param("i", $programme_id);
$stmt->execute();
$modules_result = $stmt->get_result();

$modules_lookup = [];
$modules_meta_cache = [];
while ($m_row = $modules_result->fetch_assoc()) {
    $modules_lookup[$m_row['code']] = $m_row['name'];
    $modules_meta_cache[$m_row['code']] = [
        'year' => !empty($m_row['year']) ? ucfirst(strtolower($m_row['year'])) : 'General',
        'semester' => !empty($m_row['semester']) ? ucfirst(strtolower($m_row['semester'])) : 'General'
    ];
}

// Get metrics for current session
$registered_modules = [];
$stmt = $conn->prepare("SELECT module_registered FROM student_module WHERE admission_no=? AND semester=?");
$stmt->bind_param("ss", $admission_no, $semester);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();

if ($existing && !empty($existing['module_registered'])) {
    $registered_modules = array_filter(explode('|', $existing['module_registered']));
}
$already_registered_count = count($registered_modules);

$stmt = $conn->prepare("SELECT code, name, year, semester FROM programme_module WHERE programme_id=? AND on_offer=1 ORDER BY year ASC, semester ASC, code ASC");
$stmt->bind_param("i", $programme_id);
$stmt->execute();
$on_offer_res = $stmt->get_result();
$modules = [];
while($or = $on_offer_res->fetch_assoc()) { $modules[] = $or; }

$total_modules = count($modules);
$available_units = max(0, $total_modules - $already_registered_count);

/* ==========================================================================
   6. ACTION HANDLING OPERATIONS
   ========================================================================== */
$action_message = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type']) && $_POST['action_type'] === 'register_resit') {
    $resit_code = strtoupper(trim($_POST['resit_unit_code'] ?? ''));

    if (empty($resit_code)) {
        $action_message = "<div class='error'>Please select a valid unit from your registration dropdown profile list.</div>";
    } else if (($fee_bal + 2000) > 0) {
        $action_message = "<div class='error'>❌ Financial Hold: Your current balance of <strong>KES " . number_format($fee_bal, 2) . "</strong> requires payment clearance before recording resits.</div>";
    } else if (!in_array($resit_code, $hist_check_arr)) {
        $action_message = "<div class='error'>❌ Academic Hold: You cannot apply for a resit on an unverified module history.</div>";
    } else {
        $stmt = $conn->prepare("SELECT id, module_to_be_examined FROM student_module WHERE admission_no = ? AND semester = ? LIMIT 1");
        $stmt->bind_param("ss", $admission_no, $semester);
        $stmt->execute();
        $row_match = $stmt->get_result()->fetch_assoc();
        
        $is_committed = false;
        if ($row_match) {
            $current_exams = array_filter(explode('|', $row_match['module_to_be_examined'] ?? ''));
            if (in_array($resit_code, $current_exams)) {
                $action_message = "<div class='notice'>ℹ Info: Unit " . htmlspecialchars($resit_code) . " is already indexed inside your examination lines.</div>";
            } else {
                $current_exams[] = $resit_code;
                $updated_exams_str = implode('|', $current_exams) . '|';
                
                $upd = $conn->prepare("UPDATE student_module SET module_to_be_examined = ? WHERE id = ?");
                $upd->bind_param("si", $updated_exams_str, $row_match['id']);
                $upd->execute();
                $is_committed = true;
            }
        } else {
            $exam_str = $resit_code . '|';
            $ins = $conn->prepare("INSERT INTO student_module (admission_no, semester, module_registered, module_to_be_examined, date_registered) VALUES (?, ?, '', ?, NOW())");
            $ins->bind_param("sss", $admission_no, $semester, $exam_str);
            $ins->execute();
            $is_committed = true;
        }
        
        if ($is_committed) {
            $upd_fee = $conn->prepare("UPDATE student_fee_bal SET fee_bal = fee_bal + 2000, last_updated = NOW(), last_action = 'RESIT_REGISTRATION', last_action_details = ? WHERE adm_no = ?");
            $details_str = "Registered Resit Unit: " . $resit_code;
            $upd_fee->bind_param("ss", $details_str, $admission_no);
            $upd_fee->execute();
            
            $fee_bal += 2000;
            $action_message = "<div class='badge' style='background:#e8f5e9; color:#2e7d32; padding:12px; display:block; margin-bottom:20px; font-size:14px;'>✔ Success: Resit for <strong>" . htmlspecialchars($resit_code) . "</strong> registered. KES 2,000 has been billed to your profile balance.</div>";
            
            if (!in_array($resit_code, $hist_check_arr)) {
                $hist_check_arr[] = $resit_code;
                sort($hist_check_arr);
            }
            $credit = ($fee_bal < 0) ? abs($fee_bal) : 0;
            $allowed = ($fee_per_module > 0) ? floor($credit / $fee_per_module) : 0;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_type']) && $_POST['action_type'] === 'register_normal_units') {
    $selected_units = $_POST['modules'] ?? [];
    
    if (empty($selected_units)) {
        $action_message = "<div class='error'>Please select at least one module from the structural grid options.</div>";
    } else {
        $stmt = $conn->prepare("SELECT id, module_registered, module_to_be_examined FROM student_module WHERE admission_no = ? AND semester = ? LIMIT 1");
        $stmt->bind_param("ss", $admission_no, $semester);
        $stmt->execute();
        $curr_row = $stmt->get_result()->fetch_assoc();
        
        $existing_reg = $curr_row ? array_filter(explode('|', $curr_row['module_registered'] ?? '')) : [];
        $existing_exm = $curr_row ? array_filter(explode('|', $curr_row['module_to_be_examined'] ?? '')) : [];
        
        $newly_added_count = 0;
        foreach ($selected_units as $s_code) {
            $s_code = strtoupper(trim($s_code));
            if (!in_array($s_code, $existing_reg)) {
                $newly_added_count++;
            }
        }

        if ($newly_added_count > $allowed) {
            $action_message = "<div class='error'>❌ Financial Hold: Maximum additional units allowed based on your current credit statement status is <strong>" . $allowed . "</strong>. You requested <strong>" . $newly_added_count . "</strong>.</div>";
        } else {
            foreach ($selected_units as $s_code) {
                $s_code = strtoupper(trim($s_code));
                if (!in_array($s_code, $existing_reg)) { $existing_reg[] = $s_code; }
                if (!in_array($s_code, $existing_exm)) { $existing_exm[] = $s_code; }
            }
            
            $final_reg_str = implode('|', $existing_reg) . '|';
            $final_exm_str = implode('|', $existing_exm) . '|';
            
            if ($curr_row) {
                $upd = $conn->prepare("UPDATE student_module SET module_registered = ?, module_to_be_examined = ? WHERE id = ?");
                $upd->bind_param("ssi", $final_reg_str, $final_exm_str, $curr_row['id']);
                $upd->execute();
            } else {
                $ins = $conn->prepare("INSERT INTO student_module (admission_no, semester, module_registered, module_to_be_examined, date_registered) VALUES (?, ?, ?, ?, NOW())");
                $ins->bind_param("ssss", $admission_no, $semester, $final_reg_str, $final_exm_str);
                $ins->execute();
            }
            
            if ($newly_added_count > 0) {
                $total_cost = $newly_added_count * $fee_per_module;
                $upd_fee = $conn->prepare("UPDATE student_fee_bal SET fee_bal = fee_bal + ?, last_updated = NOW(), last_action = 'REGULAR_REGISTRATION' WHERE adm_no = ?");
                $upd_fee->bind_param("ds", $total_cost, $admission_no);
                $upd_fee->execute();
                $fee_bal += $total_cost;
                
                $credit = ($fee_bal < 0) ? abs($fee_bal) : 0;
                $allowed = ($fee_per_module > 0) ? floor($credit / $fee_per_module) : 0;
            }
            
            $action_message = "<div class='badge' style='background:#e8f5e9; color:#2e7d32; padding:12px; display:block; margin-bottom:20px; font-size:14px;'>✔ Success: Enrolled into " . $newly_added_count . " new core module items successfully. Both registration paths are synced.</div>";
        }
    }
}

$page = $_GET['page'] ?? 'dashboard';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Maseno eLearning Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@300;400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*{ margin:0; padding:0; box-sizing:border-box; }
body{ font-family:'Roboto',sans-serif; background:#f4f7fb; color: #333; display: flex; min-height: 100vh; }
.sidebar{ position:fixed; left:0; top:0; width:260px; height:100%; background:#00695c; color:white; overflow-y:auto; display: flex; flex-direction: column; box-shadow: 2px 0 10px rgba(0,0,0,0.05); }
.sidebar-header{ padding:25px 20px; border-bottom:1px solid rgba(255,255,255,.12); }
.sidebar-header h2{ font-size:19px; font-weight: 500; letter-spacing: 0.5px; }
.sidebar-header p{ font-size:12px; opacity:.75; margin-top:4px; }
.security{ margin-top:15px; background:rgba(255,255,255,.12); padding:10px 12px; border-radius:6px; font-size:12px; display: flex; align-items: center; gap: 8px; }
.menu{ list-style:none; padding: 20px 0; flex-grow: 1; }
.menu li{ margin-bottom: 4px; }
.menu li a{ display:flex; align-items: center; gap: 12px; padding:13px 25px; color:rgba(255,255,255,0.85); text-decoration:none; font-size: 14.5px; transition: all .25s ease; }
.menu li a i{ font-size: 16px; width: 20px; text-align: center; }
.menu li a:hover{ background:rgba(255, 255, 255, 0.08); color: #fff; padding-left: 28px; }
.menu li.active a{ background:#e67e22; color: white; font-weight: 500; }
.footer{ padding: 20px; width:100%; text-align:center; font-size:11px; opacity:.6; border-top: 1px solid rgba(255,255,255,.08); }

.main{ margin-left:260px; width: calc(100% - 260px); min-height:100vh; display: flex; flex-direction: column; }
.topbar{ background:white; padding:15px 30px; height: 75px; display:flex; justify-content:space-between; align-items:center; box-shadow:0 2px 8px rgba(0,0,0,.04); }
.welcome h2{ font-size:20px; color:#222; font-weight: 500; }
.welcome p{ color:#777; font-size: 13px; margin-top:2px; }
.profile-container-badge { display: flex; align-items: center; gap: 12px; }
.profile-top{ text-align:right; }
.profile-top strong{ display:block; font-size:14px; color: #333; font-weight: 500; }
.profile-top span{ font-size: 12px; color: #777; }
.profile-avatar { width: 40px; height: 40px; background: #00796b; color: #fff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 15px; }
.content{ padding:30px; flex-grow: 1; max-width: 1300px; width: 100%; }

.cards{ display:grid; grid-template-columns: repeat(auto-fit,minmax(230px,1fr)); gap:20px; margin-bottom:30px; }
.card{ background:white; padding:22px; border-radius:12px; box-shadow:0 2px 12px rgba(0,0,0,.04); transition: transform .25s ease; display: flex; flex-direction: column; justify-content: center; }
.card:hover{ transform:translateY(-4px); }
.card .icon{ font-size:24px; color:#00695c; margin-bottom:12px; width: 44px; height: 44px; background: #e0f2f1; border-radius: 8px; display: flex; align-items: center; justify-content: center; }
.card h3{ font-size:13px; color:#777; font-weight: 500; text-transform: uppercase; margin-bottom:6px; }
.card h1{ font-size:26px; color:#111; font-weight: 600; }

.section{ background:white; padding:25px; border-radius:12px; box-shadow:0 2px 12px rgba(0,0,0,.04); margin-bottom:25px; }
.section h2{ color:#00695c; font-size: 18px; font-weight: 500; margin-bottom:20px; border-bottom: 2px solid #f4f7fb; padding-bottom: 10px; }

.profile-grid{ display:grid; grid-template-columns:240px auto; row-gap:16px; align-items: center; }
.profile-grid label{ font-weight:500; color: #666; font-size: 14.5px; }
.profile-grid div{ color: #111; font-size: 14.5px; }

.table-responsive { width: 100%; overflow-x: auto; }
table{ width:100%; border-collapse:collapse; margin-top: 5px; }
th{ background:#00695c; color:white; padding:14px 16px; text-align:left; font-size: 13px; font-weight: 500; text-transform: uppercase; }
td{ padding:14px 16px; border-bottom:1px solid #eee; font-size: 14px; color: #444; }
tr:hover td{ background:#f9fbfb; }

.btn{ background:#00695c; color:white; border:none; padding:12px 28px; border-radius:6px; cursor:pointer; margin-top:20px; font-weight: 500; font-size: 14px; transition: background .2s ease; }
.btn:hover{ background:#004d40; }
.btn:disabled { background: #ccc; cursor: not-allowed; }

.notice{ background:#fff9e6; border-left: 4px solid #ffcc00; color: #665200; padding:15px 20px; border-radius:6px; margin-bottom:20px; font-size: 14px; }
.badge{ display:inline-block; padding:4px 10px; border-radius:6px; background:#e0f2f1; color:#004d40; font-size:12px; font-weight: 600; font-family: monospace; border: 1px solid #b2dfdb; white-space: nowrap; text-align: center; min-width: 75px; }
.badge.resit-badge { background: #ffebee; color: #c62828; border: 1px solid #ffcdd2; }
.error { background:#ffebee; color:#c62828; padding:12px; border-radius:6px; font-size:14px; border-left:4px solid #b71c1c; margin-bottom:20px; display:block; line-height: 1.5; }
input[type="checkbox"] { accent-color: #00695c; width: 16px; height: 16px; cursor: pointer; }

/* Timeline Structs for Academic History Columns */
.timeline-block { border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; margin-bottom: 25px; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,0.02); }
.timeline-block-header { background: #f8fafc; padding: 12px 15px; margin: -20px -20px 20px -20px; border-bottom: 1px solid #e2e8f0; border-top-left-radius: 7px; border-top-right-radius: 7px; display: flex; justify-content: space-between; align-items: center; }
.timeline-block-header h3 { font-size: 15px; color: #00695c; font-weight: 600; display: flex; align-items: center; gap: 8px; }
.timeline-block-header .meta-date { font-size: 12px; color: #64748b; font-weight: 500; background: #fff; padding: 4px 10px; border-radius: 4px; border: 1px solid #e2e8f0; }
.timeline-year-group { margin-bottom: 20px; }
.timeline-year-group:last-child { margin-bottom: 0; }
.timeline-year-title { font-size: 14px; color: #334155; font-weight: 600; border-bottom: 2px solid #e2e8f0; padding-bottom: 6px; margin-bottom: 12px; text-transform: uppercase; letter-spacing: 0.5px; }
.timeline-semester-group { margin-bottom: 15px; padding-left: 5px; }
.timeline-semester-title { font-size: 13px; color: #475569; font-weight: 500; margin-bottom: 8px; display: flex; align-items: center; gap: 6px; }
</style>
</head>
<body>

<div class="sidebar">
    <div class="sidebar-header">
        <h2>Maseno University</h2>
        <p>Fountain of Excellence</p>
        <div class="security">
            <i class="fas fa-shield-alt"></i> Portal Scope: Student
        </div>
    </div>
    <ul class="menu">
        <li class="<?= $page=='dashboard' ? 'active':'' ?>"><a href="?page=dashboard"><i class="fas fa-home"></i> Dashboard</a></li>
        <li class="<?= $page=='register' ? 'active':'' ?>"><a href="?page=register"><i class="fas fa-edit"></i> Register Units</a></li>
        <li class="<?= $page=='history' ? 'active':'' ?>"><a href="?page=history"><i class="fas fa-book"></i> History</a></li>
        <li class="<?= $page=='profile' ? 'active':'' ?>"><a href="?page=profile"><i class="fas fa-user"></i> Profile</a></li>
        <li><a href="logout.php"><i class="fas fa-sign-out-alt"></i> Logout</a></li>
    </ul>
    <div class="footer">
        &copy; <?= date('Y') ?> Maseno University e-Campus
    </div>
</div>

<div class="main">
    <div class="topbar">
        <div class="welcome">
            <h2>Academic Administration Profile</h2>
        </div>
        <div class="profile-container-badge">
            <div class="profile-top">
                <strong><?= htmlspecialchars($student['name']) ?></strong>
                <span><?= htmlspecialchars($student['admission_no']) ?></span>
            </div>
            <div class="profile-avatar">
                <?= strtoupper(substr(explode(' ', $student['name'])[0], 0, 1)) ?>
            </div>
        </div>
    </div>

    <div class="content">
    <?php if(!empty($action_message)) { echo $action_message; } ?>

    <?php if($page=='dashboard'){ ?>
        <div class="cards">
            <div class="card">
                <div class="icon"><i class="fas fa-wallet"></i></div>
                <h3>Financial Statement Balance</h3>
                <h1>KES <?= number_format($fee_bal, 2) ?></h1>
            </div>
            <div class="card">
                <div class="icon"><i class="fas fa-money-bill-wave"></i></div>
                <h3>Standard Unit Cost Rate</h3>
                <h1>KES <?= number_format($fee_per_module) ?></h1>
            </div>
            <div class="card">
                <div class="icon"><i class="fas fa-calendar-alt"></i></div>
                <h3>Active Term Session</h3>
                <h1 style="font-size: 16px; margin-top: 5px; color:#00695c;"><?= htmlspecialchars($active_semester_title) ?></h1>
            </div>
            <div class="card">
                <div class="icon"><i class="fas fa-check-circle"></i></div>
                <h3>Current Enrolled Count</h3>
                <h1><?= $already_registered_count ?> Units</h1>
            </div>
        </div>

        <div class="section" style="border-top: 4px solid #00695c; padding: 40px; text-align: center;">
            <i class="fa fa-university" style="font-size: 48px; color: #00695c; margin-bottom: 15px;"></i>
            <h2>Welcome to Maseno University e-Campus</h2>
            <p style="color: #666; max-width: 600px; margin: 0 auto 20px auto; font-size: 14px; line-height: 1.6;">
                Use the navigation menu panel to manage course configurations, enroll inside core regular lecture matrices, or register for special assessment resits.
            </p>
            <div style="display: flex; gap: 15px; justify-content: center;">
                <a href="?page=register" class="btn" style="margin:0; text-decoration: none;">Enroll Units</a>
                <a href="?page=history" class="btn" style="margin:0; background:#e67e22; text-decoration: none;">View History</a>
            </div>
        </div>
    <?php } ?>

    <?php if($page=='profile'){ ?>
        <div class="section">
            <h2>Student Profile</h2>
            <div class="profile-grid">
                <label>Full Name</label><div><?= htmlspecialchars($student['name']) ?></div>
                <label>Admission Number</label><div><?= htmlspecialchars($student['admission_no']) ?></div>
                <label>Programme Enrolled</label><div><?= htmlspecialchars($student['programme_title']) ?></div>
                <label>Financial Account Status Balance</label><div style="font-weight:bold; color:#00695c;">KES <?= number_format($fee_bal, 2) ?></div>
            </div>
        </div>
    <?php } ?>

    <?php if($page=='register'){ ?>
        <div class="section" style="border-top: 4px solid #e67e22;">
            <h2>Special Case: Register Unit Resit</h2>
            <p style="font-size:13px; color:#666; margin-bottom:15px;">
                Resits incur a standardized fee of <strong>KES 2,000</strong>. You can choose from modules registered across previous historical records.
            </p>
            <form method="POST" style="display:flex; gap:15px; align-items: center; max-width: 700px;">
                <input type="hidden" name="action_type" value="register_resit">
                <select name="resit_unit_code" style="padding:11px 14px; border:1px solid #ccc; border-radius:6px; font-size:14px; font-weight:600; width:65%; background: #fff;" required>
                    <option value="">-- Choose Registered History Module --</option>
                    <?php foreach($hist_check_arr as $past_code) {
                        $p_name = $modules_lookup[$past_code] ?? 'Core Course Unit';
                        echo "<option value='".htmlspecialchars($past_code)."'>".htmlspecialchars($past_code)." - ".htmlspecialchars($p_name)."</option>";
                    } ?>
                </select>
                <button type="submit" class="btn" style="margin-top:0; padding:11px 20px; background:#e67e22; width:35%;">Register Resit</button>
            </form>
        </div>

        <div class="section" style="border-top: 4px solid #00695c;">
            <div style="margin-bottom: 25px;">
                <h2 style="margin-bottom:5px; border:none; padding:0;">Available Unit Catalog Matrix</h2>
                <p style="font-size: 13px; color:#666;">
                    Current Active Enrollment Session: <strong><?= htmlspecialchars($active_semester_title) ?></strong> | 
                    Max additional units allowed to check box: <strong><?= $allowed ?></strong>
                </p>
            </div>

            <?php
            $grouped_modules = [];
            foreach($modules as $module) {
                $db_year = !empty($module['year']) ? ucfirst(strtolower($module['year'])) . " Year" : "Other Units";
                $db_sem  = !empty($module['semester']) ? ucfirst(strtolower($module['semester'])) . " Semester" : "General";
                $grouped_modules[$db_year][$db_sem][] = $module;
            }
            uksort($grouped_modules, function($a, $b) {
                $order = ['First Year' => 1, 'Second Year' => 2, 'Third Year' => 3, 'Fourth Year' => 4];
                return ($order[$a] ?? 9) <=> ($order[$b] ?? 9);
            });
            ?>

            <form method="POST">
                <input type="hidden" name="action_type" value="register_normal_units">
                <?php 
                $has_selectable = false;
                if (empty($grouped_modules)) {
                    echo "<div class='notice'>No active curriculum modules indexed for this structural line.</div>";
                } else {
                    foreach($grouped_modules as $year_title => $semesters_list) {
                        echo "<h3 style='color:#333; margin:20px 0 10px 0; border-bottom:1px solid #ddd; padding-bottom:5px; font-size:16px;'>" . htmlspecialchars($year_title) . "</h3>";
                        foreach($semesters_list as $sem_title => $units_list) {
                            echo "<h4 style='color:#666; margin:10px 0 5px 10px; font-size:14px; font-weight:500;'>" . htmlspecialchars($sem_title) . "</h4>";
                            echo "<div class='table-responsive' style='margin-bottom:15px; padding-left:10px;'>";
                            echo "<table><thead><tr><th style='width:60px;'>Select</th><th style='width:120px;'>Code</th><th>Unit Title</th><th>Status</th></tr></thead><tbody>";
                            foreach($units_list as $unit) {
                                $is_registered = in_array($unit['code'], $registered_modules);
                                $row_class = $is_registered ? "style='background:#e8f5e9;'" : "";
                                echo "<tr $row_class>";
                                echo "<td>";
                                if($is_registered) {
                                    echo "<input type='checkbox' checked disabled>";
                                    echo "<input type='hidden' name='modules[]' value='".htmlspecialchars($unit['code'])."'>";
                                } else {
                                    $has_selectable = true;
                                    echo "<input type='checkbox' name='modules[]' class='new-module' value='".htmlspecialchars($unit['code'])."'>";
                                }
                                echo "</td>";
                                echo "<td style='font-family:monospace; font-weight:600;'>".htmlspecialchars($unit['code'])."</td>";
                                echo "<td>".htmlspecialchars($unit['name'])."</td>";
                                echo "<td>" . ($is_registered ? "<span class='badge'>Registered</span>" : "Available") . "</td>";
                                echo "</tr>";
                            }
                            echo "</tbody></table></div>";
                        }
                    }
                }
                ?>
                <button type="submit" class="btn" id="save-reg-btn" <?= !$has_selectable ? 'disabled' : '' ?>>Save Registration Metrics</button>
            </form>
        </div>
    <?php } ?>

    <?php if($page == 'history'){ 
        $history_semester_filter = $_GET['history_semester'] ?? 'all';
    ?>
        <div class="section" style="border-top: 4px solid #00695c;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; flex-wrap: wrap; gap: 15px;">
                <div>
                    <h2 style="margin:0; border:none; padding:0;">Comprehensive Academic & Enrollment History</h2>
                    <p style="font-size:12px; color:#666;">Historical log of your registered units and examination status compiled across semesters</p>
                </div>
                <div>
                    <select onchange="location = '?page=history&history_semester=' + encodeURIComponent(this.value);" style="padding:8px 14px; border:1px solid #ccc; border-radius:6px; font-size:13px; font-weight:600; cursor:pointer; background:#fff; color:#00695c; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                        <option value="all" <?= $history_semester_filter == 'all' ? 'selected':'' ?>>All Semesters</option>
                        <?php foreach($all_unique_semesters as $raw_sem_date) { 
                            $sem_label = $semesters_map[$raw_sem_date] ?? $raw_sem_date;
                        ?>
                            <option value="<?= htmlspecialchars($raw_sem_date) ?>" <?= $history_semester_filter == $raw_sem_date ? 'selected':'' ?>><?= htmlspecialchars($sem_label) ?></option>
                        <?php } ?>
                    </select>
                </div>
            </div>

            <?php
            $hist_query_str = "SELECT semester, module_registered, module_to_be_examined, date_registered FROM student_module WHERE admission_no = ?";
            if ($history_semester_filter !== 'all') {
                $hist_query_str .= " AND semester = ?";
            }
            $hist_query_str .= " ORDER BY semester DESC";

            $stmt_hist = $conn->prepare($hist_query_str);
            if ($history_semester_filter !== 'all') {
                $stmt_hist->bind_param("ss", $admission_no, $history_semester_filter);
            } else {
                $stmt_hist->bind_param("s", $admission_no);
            }
            
            $stmt_hist->execute();
            $hist_page_res = $stmt_hist->get_result();

            if ($hist_page_res->num_rows === 0) {
                echo "<div style='text-align:center; color:#888; padding:50px; background:#fff; border-radius:8px; border:1px dashed #ccc;'>No academic logs indexed for the chosen timeline parameter.</div>";
            } else {
                while ($h_row = $hist_page_res->fetch_assoc()) {
                    $reg_arr = array_filter(explode('|', $h_row['module_registered'] ?? ''));
                    $exm_arr = array_filter(explode('|', $h_row['module_to_be_examined'] ?? ''));
                    $resit_arr = array_diff($exm_arr, $reg_arr);
                    
                    $readable_sem = $semesters_map[$h_row['semester']] ?? $h_row['semester'];
                    $formatted_date = !empty($h_row['date_registered']) ? date('d-M-Y H:i', strtotime($h_row['date_registered'])) : 'N/A';

                    $sorted_reg = [];
                    foreach($reg_arr as $code) {
                        $meta = $modules_meta_cache[$code] ?? ['year' => 'General Curriculum', 'semester' => 'Core Session'];
                        $sorted_reg[$meta['year']][$meta['semester']][] = $code;
                    }

                    $sorted_exm = [];
                    foreach($exm_arr as $code) {
                        $meta = $modules_meta_cache[$code] ?? ['year' => 'General Curriculum', 'semester' => 'Core Session'];
                        $sorted_exm[$meta['year']][$meta['semester']][] = $code;
                    }
                    
                    $year_sort_func = function($a, $b) {
                        $order = ['First Year' => 1, 'Second Year' => 2, 'Third Year' => 3, 'Fourth Year' => 4];
                        return ($order[$a] ?? 9) <=> ($order[$b] ?? 9);
                    };
                    uksort($sorted_reg, $year_sort_func);
                    uksort($sorted_exm, $year_sort_func);
                    ?>
                    
                    <div class="timeline-block">
                        <div class="timeline-block-header">
                            <h3><i class="fa fa-calendar-check"></i> <?= htmlspecialchars($readable_sem) ?></h3>
                            <span class="meta-date"><strong>Processed on:</strong> <?= htmlspecialchars($formatted_date) ?></span>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 25px;">
                            <div>
                                <h4 style="font-size: 13px; color: #00695c; font-weight: 600; text-transform: uppercase; margin-bottom: 15px; display: flex; align-items: center; gap: 6px;">
                                    <i class="fa fa-book-reader"></i> Modules Registered (Lectures)
                                </h4>
                                
                                <?php if (empty($reg_arr)) { ?>
                                    <p style="color:#aaa; font-style:italic; font-size:13px; padding-left:5px;">No active regular lecture records found for this block.</p>
                                <?php } else { 
                                    foreach($sorted_reg as $year_title => $semesters_list) { ?>
                                        <div class="timeline-year-group">
                                            <div class="timeline-year-title"><?= htmlspecialchars($year_title) ?></div>
                                            <?php foreach($semesters_list as $sem_title => $codes) { ?>
                                                <div class="timeline-semester-group">
                                                    <div class="timeline-semester-title"><i class="fa fa-chevron-right" style="font-size:10px; color:#00695c;"></i> <?= htmlspecialchars($sem_title) ?></div>
                                                    <div class="table-responsive">
                                                        <table>
                                                            <thead>
                                                                <tr>
                                                                    <th style="width:110px; padding:8px 12px; font-size:11px;">Code</th>
                                                                    <th style="padding:8px 12px; font-size:11px;">Unit Title</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <?php foreach($codes as $code) { 
                                                                    $title = $modules_lookup[$code] ?? 'Core Curricular Module';
                                                                ?>
                                                                    <tr>
                                                                        <td style="padding:8px 12px; font-family:monospace; font-weight:600;"><span class="badge"><?= htmlspecialchars($code) ?></span></td>
                                                                        <td style="padding:8px 12px; font-size:13px;"><?= htmlspecialchars($title) ?></td>
                                                                    </tr>
                                                                <?php } ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </div>
                                            <?php } ?>
                                        </div>
                                    <?php } 
                                } ?>
                            </div>

                            <div>
                                <h4 style="font-size: 13px; color: #e67e22; font-weight: 600; text-transform: uppercase; margin-bottom: 15px; display: flex; align-items: center; gap: 6px;">
                                    <i class="fa fa-file-invoice"></i> Modules To Be Examined
                                </h4>
                                
                                <?php if (empty($exm_arr)) { ?>
                                    <p style="color:#aaa; font-style:italic; font-size:13px; padding-left:5px;">No active evaluation entries logged for this block.</p>
                                <?php } else { 
                                    foreach($sorted_exm as $year_title => $semesters_list) { ?>
                                        <div class="timeline-year-group">
                                            <div class="timeline-year-title"><?= htmlspecialchars($year_title) ?></div>
                                            <?php foreach($semesters_list as $sem_title => $codes) { ?>
                                                <div class="timeline-semester-group">
                                                    <div class="timeline-semester-title"><i class="fa fa-chevron-right" style="font-size:10px; color:#e67e22;"></i> <?= htmlspecialchars($sem_title) ?></div>
                                                    <div class="table-responsive">
                                                        <table>
                                                            <thead>
                                                                <tr>
                                                                    <th style="width:110px; padding:8px 12px; font-size:11px; background:#a65100;">Code</th>
                                                                    <th style="padding:8px 12px; font-size:11px; background:#a65100;">Unit Title</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <?php foreach($codes as $code) { 
                                                                    $title = $modules_lookup[$code] ?? 'Examination Evaluation Module';
                                                                    $is_resit = in_array($code, $resit_arr);
                                                                    $badge_class = $is_resit ? "badge resit-badge" : "badge";
                                                                    $label_suffix = $is_resit ? " <span class='badge resit-badge' style='min-width:auto; padding:2px 6px; font-size:10px; vertical-align:middle;'>Resit</span>" : "";
                                                                ?>
                                                                    <tr>
                                                                        <td style="padding:8px 12px; font-family:monospace; font-weight:600;"><span class="<?= $badge_class ?>"><?= htmlspecialchars($code) ?></span></td>
                                                                        <td style="padding:8px 12px; font-size:13px;"><?= htmlspecialchars($title) . $label_suffix ?></td>
                                                                    </tr>
                                                                <?php } ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </div>
                                            <?php } ?>
                                        </div>
                                    <?php } 
                                } ?>
                            </div>
                        </div>
                    </div>
                    
                    <?php
                }
            }
            ?>
        </div>
    <?php } ?>
    </div>
</div>

</body>
</html>