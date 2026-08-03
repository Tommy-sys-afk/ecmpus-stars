
<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

if (!isset($_SESSION['admission_no'])) {
    header("Location: login.php");
    exit();
}

$admission_no = $_SESSION['admission_no'];

// Initialize navigation routing early
$page = $_GET['page'] ?? 'dashboard';

// 1. DICTIONARY LOOKUP
$semesters_map = [];
$all_unique_semesters = [];
$sem_query = $conn->query("SELECT start_date, description FROM semester ORDER BY start_date DESC");
while($s_row = $sem_query->fetch_assoc()) {
    $semesters_map[$s_row['start_date']] = $s_row['description'];
    $all_unique_semesters[] = $s_row['start_date'];
}

// 2. EXCEL EXPORT ENGINE
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    $filter_sem = $_GET['filter_semester'] ?? 'all';
    header("Content-Type: application/vnd.ms-excel");
    header("Content-Disposition: attachment; filename=Student_Academic_Module_Report_" . date('Y-m-d') . ".xls");
    echo "<table border='1'><tr><th>No</th><th>Admission No</th><th>Name</th><th>Programme</th><th>Registered Units</th><th>No. Units</th><th>Semester</th><th>Date Registered</th></tr>";
    $query_str = "SELECT sm.*, s.name AS student_name, p.name AS programme_name FROM student_module sm JOIN student_new s ON sm.admission_no = s.admission_no JOIN programme p ON s.programme_id = p.id WHERE sm.admission_no = ?";
    if ($filter_sem !== 'all') $query_str .= " AND sm.semester = ?";
    $query_str .= " ORDER BY sm.semester ASC, sm.date_registered ASC";
    $stmt_exp = $conn->prepare($query_str);
    if ($filter_sem !== 'all') $stmt_exp->bind_param("ss", $admission_no, $filter_sem);
    else $stmt_exp->bind_param("s", $admission_no);
    $stmt_exp->execute();
    $exp_res = $stmt_exp->get_result();
    $idx = 1;
    while ($row = $exp_res->fetch_assoc()) {
        $reg_units = array_filter(explode('|', $row['module_registered'] ?? ''));
        echo "<tr><td>".$idx++."</td><td>".htmlspecialchars($row['admission_no'])."</td><td>".htmlspecialchars($row['student_name'])."</td><td>".htmlspecialchars($row['programme_name'])."</td><td>".htmlspecialchars(implode(', ', $reg_units))."</td><td>".count($reg_units)."</td><td>".htmlspecialchars($semesters_map[$row['semester']] ?? $row['semester'])."</td><td>".(!empty($row['date_registered']) ? date('d-M-Y H:i', strtotime($row['date_registered'])) : 'N/A')."</td></tr>";
    }
    echo "</table>";
    exit();
}

// 3. DATA DISCOVERY
$stmt = $conn->prepare("SELECT s.*, p.name AS programme_title FROM student_new s JOIN programme p ON s.programme_id = p.id WHERE s.admission_no=?");
$stmt->bind_param("s", $admission_no);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$programme_id = $student['programme_id'];
$stmt = $conn->prepare("SELECT fee_per_module FROM programme WHERE id=?");
$stmt->bind_param("i", $programme_id);
$stmt->execute();
$programme = $stmt->get_result()->fetch_assoc();
$fee_per_module = $programme['fee_per_module'] ?? 0;
$res = $conn->query("SELECT * FROM semester WHERE current=1 LIMIT 1");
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

// 4. SEED ACADEMIC HISTORY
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

// 5. MASTER MODULE LOOKUP
$stmt = $conn->prepare("SELECT code, name FROM programme_module WHERE programme_id=?");
$stmt->bind_param("i", $programme_id);
$stmt->execute();
$modules_result = $stmt->get_result();
$modules_lookup = [];
while ($m_row = $modules_result->fetch_assoc()) { $modules_lookup[$m_row['code']] = $m_row['name']; }

// 6. ACTION HANDLING (Shortened for brevity - ensure your logic is kept as per original)
// ... (The rest of your POST logic remains exactly as provided in your snippet) ...
?>
<!DOCTYPE html>
<html>
</html>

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

// Initialize navigation routing early to prevent scope warnings across contextual frames
$page = $_GET['page'] ?? 'dashboard';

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
    echo "<tr style='background-color:#0ea5d9; color:#ffffff; font-weight:bold;'>";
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
                
                $upd = $conn->prepare("UPDATE student_module SET module_to_be_examined = ?, date_registered = NOW() WHERE id = ?");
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
            $upd_fee = $conn->prepare("UPDATE student_fee_bal SET fee_bal = fee_bal + 2000, last_update = NOW(), last_action = 'RESIT_REGISTRATION', last_action_details = ? WHERE adm_no = ?");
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
                $upd = $conn->prepare("UPDATE student_module SET module_registered = ?, module_to_be_examined = ?, date_registered = NOW() WHERE id = ?");
                $upd->bind_param("ssi", $final_reg_str, $final_exm_str, $curr_row['id']);
                $upd->execute();
            } else {
                $ins = $conn->prepare("INSERT INTO student_module (admission_no, semester, module_registered, module_to_be_examined, date_registered) VALUES (?, ?, ?, ?, NOW())");
                $ins->bind_param("ssss", $admission_no, $semester, $final_reg_str, $final_exm_str);
                $ins->execute();
            }
            
            if ($newly_added_count > 0) {
                $total_cost = $newly_added_count * $fee_per_module;
                $upd_fee = $conn->prepare("UPDATE student_fee_bal SET fee_bal = fee_bal + ?, last_update = NOW(), last_action = 'REGULAR_REGISTRATION' WHERE adm_no = ?");
                $upd_fee->bind_param("ds", $total_cost, $admission_no);
                $upd_fee->execute();
                $fee_bal += $total_cost;
                
                $credit = ($fee_bal < 0) ? abs($fee_bal) : 0;
                $allowed = ($fee_per_module > 0) ? floor($credit / $fee_per_module) : 0;
            }
            
            $action_message = "<div class='badge' style='background:#e8f5e9; color:#2e7d32; padding:12px; display:block; margin-bottom:20px; font-size:14px;'>✔ Success: Enrolled into " . $newly_added_count . " new core module items successfully. Both registration paths are synced.</div>";
            $already_registered_count = count($existing_reg);
        }
    }
}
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
body{ font-family:'Roboto',sans-serif; background:#f5f7fa; color: #333; display: flex; min-height: 100vh; }
.sidebar{ position:fixed; left:0; top:0; width:260px; height:100%; background:#08a4d8; color:white; overflow-y:auto; display: flex; flex-direction: column; box-shadow: 3px 0 16px rgba(15,23,42,.08); }
.sidebar-header{ padding:25px 20px; border-bottom:1px solid rgba(255,255,255,.12); }
.sidebar-header h2{ font-size:19px; font-weight: 500; letter-spacing: 0.5px; }
.sidebar-header p{ font-size:12px; opacity:.75; margin-top:4px; }
.security{ margin-top:15px; background:rgba(255,255,255,.12); padding:10px 12px; border-radius:6px; font-size:12px; display: flex; align-items: center; gap: 8px; }
.menu{ list-style:none; padding: 20px 0; flex-grow: 1; }
.menu li{ margin-bottom: 4px; }
.menu li a{ display:flex; align-items: center; gap: 12px; padding:13px 25px; color:rgba(255,255,255,0.85); text-decoration:none; font-size: 14.5px; transition: all .25s ease; }
.menu li a i{ font-size: 16px; width: 20px; text-align: center; }
.menu li a:hover{ background:rgba(255, 255, 255, 0.08); color: #fff; padding-left: 28px; }
.menu li.active a{ background:#ec9b12; color: white; font-weight: 500; }
.footer{ padding: 20px; width:100%; text-align:center; font-size:11px; opacity:.6; border-top: 1px solid rgba(255,255,255,.08); }

.main{ margin-left:260px; width: calc(100% - 260px); min-height:100vh; display: flex; flex-direction: column; }
.topbar{ background:white; padding:15px 30px; height: 75px; display:flex; justify-content:space-between; align-items:center; box-shadow:0 2px 8px rgba(0,0,0,.04); }
.welcome h2{ font-size:20px; color:#222; font-weight: 500; }
.welcome p{ color:#777; font-size: 13px; margin-top:2px; }
.profile-container-badge { display: flex; align-items: center; gap: 12px; }
.profile-top{ text-align:right; }
.profile-top strong{ display:block; font-size:14px; color: #333; font-weight: 500; }
.profile-top span{ font-size: 12px; color: #777; }
.profile-avatar { width: 40px; height: 40px; background: #0ea5d9; color: #fff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 15px; }
.content{ padding:30px; flex-grow: 1; max-width: 1300px; width: 100%; }

.cards{ display:grid; grid-template-columns: repeat(auto-fit,minmax(220px,1fr)); gap:20px; margin-bottom:30px; }
.card{ background:white; padding:22px; border-radius:12px; box-shadow:0 2px 12px rgba(0,0,0,.04); transition: transform .25s ease; display: flex; flex-direction: column; justify-content: center; text-decoration: none; }
.card:hover{ transform:translateY(-4px); }
.card .icon{ font-size:24px; color:#0ea5d9; margin-bottom:12px; width: 44px; height: 44px; background: #e0f2fe; border-radius: 8px; display: flex; align-items: center; justify-content: center; }
.card h3{ font-size:13px; color:#777; font-weight: 500; text-transform: uppercase; margin-bottom:6px; }
.card h1{ font-size:26px; color:#111; font-weight: 600; }

.summary-mini-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0; background: #f8fafc; border: 1px solid #dbe5ef; border-radius: 10px; padding: 20px 0; margin-bottom: 25px; }
.mini-stat-item { display: flex; flex-direction: column; justify-content: center; min-width: 0; padding: 0 22px; border-left: 1px solid #dbe5ef; }
.mini-stat-item:first-child { border-left: 0; }
.mini-stat-label { font-size: 12px; line-height: 1.3; text-transform: uppercase; color: #64748b; font-weight: 500; letter-spacing: .04em; margin-bottom: 8px; }
.mini-stat-val { font-size: 34px; line-height: 1; font-weight: 800; color: #0d9ddb; letter-spacing: 0; }

.section{ background:white; padding:25px; border-radius:12px; box-shadow:0 2px 12px rgba(0,0,0,.04); margin-bottom:25px; }
.section h2{ color:#0ea5d9; font-size: 18px; font-weight: 500; margin-bottom:20px; border-bottom: 2px solid #f5f7fa; padding-bottom: 10px; }

.profile-grid{ display:grid; grid-template-columns:240px auto; row-gap:16px; align-items: center; }
.profile-grid label{ font-weight:500; color: #666; font-size: 14.5px; }
.profile-grid div{ color: #111; font-size: 14.5px; }

.table-responsive { width: 100%; overflow-x: auto; }
table{ width:100%; border-collapse:collapse; margin-top: 5px; }
th{ background:#0ea5d9; color:white; padding:14px 16px; text-align:left; font-size: 13px; font-weight: 500; text-transform: uppercase; }
td{ padding:14px 16px; border-bottom:1px solid #eee; font-size: 14px; color: #444; }
tr:hover td{ background:#f9fbfb; }

.btn{ background:#0ea5d9; color:white; border:none; padding:12px 28px; border-radius:6px; cursor:pointer; margin-top:20px; font-weight: 500; font-size: 14px; transition: background .2s ease; }
.btn:hover{ background:#008fc4; }
.btn:disabled { background: #ccc; cursor: not-allowed; }

.notice{ background:#fff9e6; border-left: 4px solid #ffcc00; color: #665200; padding:15px 20px; border-radius:6px; margin-bottom:20px; font-size: 14px; }
.badge{ display:inline-block; padding:4px 10px; border-radius:6px; background:#e0f2fe; color:#0284c7; font-size:12px; font-weight: 600; font-family: monospace; border: 1px solid #bae6fd; white-space: nowrap; text-align: center; min-width: 75px; }
.error { background:#ffebee; color:#c62828; padding:12px; border-radius:6px; font-size:14px; border-left:4px solid #b71c1c; margin-bottom:20px; display:block; line-height: 1.5; }
input[type="checkbox"] { accent-color: #0ea5d9; width: 16px; height: 16px; cursor: pointer; }

/* Collapsible Semesters Accordion Engineering Layout */
.semester-accordion { border: 1px solid #dbe5ef; border-radius: 10px; margin-bottom: 16px; overflow: hidden; background: #fff; box-shadow: 0 1px 3px rgba(15,23,42,0.03); transition: border-color .25s ease, box-shadow .25s ease; }
.semester-accordion:hover { border-color: #cbd8e6; box-shadow: 0 8px 20px rgba(15,23,42,0.05); }
.semester-accordion summary { min-height: 66px; display: grid; grid-template-columns: minmax(220px, 1fr) auto; align-items: center; gap: 22px; padding: 18px 22px; background: #fff; cursor: pointer; user-select: none; font-weight: 500; color: #1f2937; list-style: none; transition: background 0.25s ease, color 0.25s ease; }
.semester-accordion summary::-webkit-details-marker { display: none; }
.semester-accordion summary:hover { background: #f8fafc; }
.semester-accordion[open] summary { background: #eaf6ff; border-bottom: 1px solid #dbe5ef; color: #0d9ddb; }
.semester-meta-trigger { display: flex; align-items: center; gap: 12px; min-width: 0; }
.semester-meta-trigger i { color: #94a3b8; transition: transform 0.25s ease, color 0.25s ease; font-size: 14px; width: 16px; text-align: center; }
.semester-accordion[open] .semester-meta-trigger i { transform: rotate(90deg); color: #0d9ddb; }
.semester-title-text { min-width: 0; font-size: 17px; font-weight: 800; color: #1f2937; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.semester-summary-badges { display: flex; align-items: center; justify-content: flex-end; gap: 14px; font-size: 12px; flex-wrap: wrap; }
.sem-badge-pill { display: inline-flex; align-items: center; min-height: 28px; background: #e2e8f0; color: #475569; padding: 6px 12px; border-radius: 999px; font-weight: 700; line-height: 1; transition: transform .2s ease, box-shadow .2s ease; }
.sem-badge-pill:hover { transform: translateY(-1px); box-shadow: 0 4px 10px rgba(15,23,42,.08); }
.sem-badge-pill.active-pill { background: #dcfce7; color: #15803d; font-weight: 700; }
.sem-badge-pill.resit-pill { background: #fee2e2; color: #b91c1c; font-weight: 800; }

.accordion-body { padding: 22px; background: #fff; animation: accordionReveal .24s ease; }
@keyframes accordionReveal { from { opacity: 0; transform: translateY(-4px); } to { opacity: 1; transform: translateY(0); } }
.accordion-row-split { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 36px; align-items: start; margin-bottom: 8px; }
.accordion-col { min-width: 0; }
.accordion-col h5 { min-height: 34px; display: flex; align-items: center; font-size: 16px; text-transform: none; color: #1f2937; font-weight: 800; letter-spacing: 0; margin: 0 0 14px; padding-bottom: 10px; border-bottom: 1px solid #dbe5ef; }

/* Optimized Side-By-Side Dense Grid Layout (2 columns per box list) */
.compact-unit-columns { display: grid; grid-template-columns: 1fr; gap: 12px; }
.compact-unit-card { min-height: 50px; display: flex; align-items: center; gap: 12px; background: #fff; border: 1px solid #dbe5ef; padding: 10px 12px; border-radius: 9px; margin-bottom: 0; font-size: 14px; transition: border-color .22s ease, box-shadow .22s ease, transform .22s ease, background .22s ease; }
.compact-unit-card:hover { border-color: #b9c8d8; box-shadow: 0 8px 18px rgba(15,23,42,0.07); transform: translateY(-1px); }
.compact-unit-card .c-code { flex: 0 0 78px; width: 78px; min-height: 28px; display: inline-flex; align-items: center; justify-content: center; font-family: Consolas, monospace; font-weight: 800; color: #0d9ddb; background: #eaf6ff; border: 1px solid #bfe4fb; padding: 4px 8px; border-radius: 7px; font-size: 12px; line-height: 1; white-space: nowrap; }
.compact-unit-card .c-name { color: #1f2937; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; flex: 1 1 auto; min-width: 0; font-size: 14px; line-height: 1.35; }
.compact-unit-card .resit-indicator { flex: 0 0 auto; background: #ef4444; color: white; font-size: 10px; font-weight: 800; padding: 5px 9px; border-radius: 999px; text-transform: uppercase; margin-left: auto; letter-spacing: 0.04em; }
.compact-unit-card.resit-card { background: #fff5f5; border-color: #fecaca; border-left: 4px solid #ef4444; }
.compact-unit-card.resit-card:hover { border-color: #fca5a5; box-shadow: 0 8px 18px rgba(239,68,68,0.10); }
.compact-unit-card.resit-card .c-code { background:#fee2e2; color:#b91c1c; border-color:#fca5a5; }

.accordion-footer-meta { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-top: 14px; padding-top: 12px; border-top: 1px solid #f1f5f9; font-size: 11.5px; color: #64748b; }
.accordion-footer-meta strong { color: #475569; font-weight: 700; }

@media (max-width: 980px) {
    .semester-accordion summary { grid-template-columns: 1fr; gap: 12px; }
    .semester-summary-badges { justify-content: flex-start; }
    .accordion-row-split { gap: 24px; }
}

@media (max-width: 760px) {
    .summary-mini-grid { grid-template-columns: 1fr 1fr; }
    .mini-stat-item:nth-child(odd) { border-left: 0; }
    .mini-stat-item { padding: 16px 18px; border-top: 1px solid #dbe5ef; }
    .mini-stat-item:nth-child(1), .mini-stat-item:nth-child(2) { border-top: 0; }
    .mini-stat-val { font-size: 30px; }
    .accordion-row-split { grid-template-columns: 1fr; }
    .accordion-footer-meta { align-items: flex-start; flex-direction: column; }
}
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
        <li class="<?= $page=='register' ? 'active':'' ?>">
    <a href="?page=register">
        <i class="fas fa-edit"></i> Register Units
    </a>
</li>

<li class="<?= $page=='missing_marks' ? 'active':'' ?>">
    <a href="?page=missing_marks">
        <i class="fas fa-exclamation-triangle"></i> Report Missing Mark
    </a>
</li>

<li class="<?= $page=='register_resit' ? 'active':'' ?>">
    <a href="?page=register_resit">
        <i class="fas fa-triangle-exclamation"></i> Register Resit
    </a>
</li>

<li class="<?= $page=='august_2026_exam_verification' ? 'active':'' ?>">
    <a href="?page=august_2026_exam_verification">
        <i class="fas fa-clipboard-check"></i> August 2026 Exam Verification
    </a>
</li>

<li>
    <a href="pgde_teaching_practice.php">
        <i class="fas fa-graduation-cap"></i> PGDE Teaching Practice
    </a>
</li>

<li class="<?= $page=='history' ? 'active':'' ?>">
    <a href="?page=history">
        <i class="fas fa-book"></i> History
    </a>
</li>
    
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

    <?php if($page=='dashboard'){ 
        // 1. Resolve Human-Readable Financial Details
        $display_financial_title = "Outstanding Balance";
        $display_financial_class = "color: #c62828;"; // Red for owing
        $absolute_balance = $fee_bal;

        if ($fee_bal < 0) {
            $display_financial_title = "Credit Balance (Overpaid)";
            $display_financial_class = "color: #2e7d32;"; // Green for credit
            $absolute_balance = abs($fee_bal);
        }

        // 2. Resolve Dynamic Registration & Fee Clearance Statuses
        $is_registered_this_term = ($already_registered_count > 0);
        $is_cleared_financially = ($fee_bal <= 0 || $allowed > 0);

        // 3. Calculate Progress Percentage safely
        $progress_percent = 0;
        if ($total_modules > 0) {
            $progress_percent = min(100, round(($already_registered_count / $total_modules) * 100));
        }

        // 4. Determine Threshold Color Coding for Metrics Display
        if ($progress_percent < 50) {
            $metric_color = '#dc2626'; // Red
        } elseif ($progress_percent < 80) {
            $metric_color = '#ea580c'; // Orange
        } else {
            $metric_color = '#16a34a'; // Green
        }

        // 5. Fetch the latest registration metadata for metrics calculation aggregates
        $total_semesters_cnt = 0;
        $total_registered_cnt = 0;
        $total_exam_cnt = 0;
        $total_resits_cnt = 0;
        $db_last_action_type = 'SYSTEM_INIT';

        $calc_stmt = $conn->prepare("SELECT module_registered, module_to_be_examined, date_registered FROM student_module WHERE admission_no = ?");
        $calc_stmt->bind_param("s", $admission_no);
        $calc_stmt->execute();
        $calc_res = $calc_stmt->get_result();
        $total_semesters_cnt = $calc_res->num_rows;

        $last_activity_date = null;
        while($c_row = $calc_res->fetch_assoc()) {
            $r_arr = array_filter(explode('|', $c_row['module_registered'] ?? ''));
            $e_arr = array_filter(explode('|', $c_row['module_to_be_examined'] ?? ''));
            
            $total_registered_cnt += count($r_arr);
            $total_exam_cnt += count($e_arr);
            
            foreach($e_arr as $e_u) {
                if(!in_array($e_u, $r_arr)) {
                    $total_resits_cnt++;
                }
            }
            if (!empty($c_row['date_registered'])) {
                $last_activity_date = strtotime($c_row['date_registered']);
            }
        }

        // Check if fee balance record yields alternative timestamps or descriptors
        $fee_meta_stmt = $conn->prepare("SELECT last_update, last_action FROM student_fee_bal WHERE adm_no = ?");
        $fee_meta_stmt->bind_param("s", $admission_no);
        $fee_meta_stmt->execute();
        $fee_meta_row = $fee_meta_stmt->get_result()->fetch_assoc();
        if ($fee_meta_row) {
            if (!empty($fee_meta_row['last_update']) && (strtotime($fee_meta_row['last_update']) > $last_activity_date)) {
                $last_activity_date = strtotime($fee_meta_row['last_update']);
            }
            if (!empty($fee_meta_row['last_action'])) {
                $db_last_action_type = $fee_meta_row['last_action'];
            }
        }

        $display_last_reg_str = ($last_activity_date) ? date('d M Y', $last_activity_date) : 'N/A';
        $display_activity_time = ($last_activity_date) ? date('d M Y, g:i A', $last_activity_date) : 'No recent updates';
    ?>
        <!-- Top Metrics Cards Row -->
        <div class="cards">
            <div class="card">
                <div class="icon" style="background: #e0f2fe;"><i class="fas fa-wallet" style="color:#0ea5d9;"></i></div>
                <h3><?= $display_financial_title ?></h3>
                <h1 style="<?= $display_financial_class ?>; font-size: 22px;">KES <?= number_format($absolute_balance, 2) ?></h1>
            </div>
            <div class="card">
                <div class="icon" style="background: #fef3c7;"><i class="fas fa-shield-halved" style="color:#d97706;"></i></div>
                <h3>Fee Clearance Status</h3>
                <h1 style="font-size: 16px; margin-top: 5px; font-weight:700;">
                    <?= $is_cleared_financially ? "<span style='color:#16a34a;'><i class='fa fa-check-circle'></i> Cleared</span>" : "<span style='color:#dc2626;'><i class='fa fa-times-circle'></i> Hold / Uncleared</span>" ?>
                </h1>
            </div>
            <div class="card">
                <div class="icon" style="background: #e0f2fe;"><i class="fas fa-file-signature" style="color:#0369a1;"></i></div>
                <h3>Registration Status</h3>
                <h1 style="font-size: 16px; margin-top: 5px; font-weight:700;">
                    <?= $is_registered_this_term ? "<span style='color:#16a34a;'><i class='fa fa-check-circle'></i> Active & Enrolled</span>" : "<span style='color:#ea580c;'><i class='fa fa-exclamation-triangle'></i> Pending Registration</span>" ?>
                </h1>
            </div>
            <!-- Interactive Linkage Context (Fix 4): Clickable Active Semester Anchor -->
            <a href="?page=register" class="card" style="border: 1px dashed rgba(14,165,217,0.3); background: #fafdfc;">
                <div class="icon" style="background: #f0fdf4;"><i class="fas fa-calendar-check" style="color:#16a34a;"></i></div>
                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <h3>Active Term Session</h3>
                    <i class="fa fa-arrow-right-to-bracket" style="font-size: 11px; color: #0ea5d9; opacity: 0.7;"></i>
                </div>
                <h1 style="font-size: 14px; margin-top: 5px; color:#0ea5d9; font-weight:600; text-decoration: underline;"><?= htmlspecialchars($active_semester_title) ?></h1>
            </a>
        </div>

        <!-- Master Centerpiece Portal Grid Layout -->
        <div style="display: grid; grid-template-columns: 1.6fr 1fr; gap: 25px; margin-bottom: 30px; align-items: start;">
            
            <!-- Left Column Content Section Block -->
            <div style="display: flex; flex-direction: column; gap: 25px;">
                
                <!-- Registration Progress Section -->
                <div class="section" style="margin-bottom:0;">
                    <h2>Current Term Registration Progress</h2>
                    <div style="margin: 15px 0 10px 0;">
                        <div style="display: flex; justify-content: space-between; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 8px;">
                            <span><?= $already_registered_count ?> / <?= $total_modules ?> Units Successfully Logged</span>
                            <!-- Dynamic Structural Metric Color Feedback (Fix 2) -->
                            <span style="color: <?= $metric_color ?>; font-weight: 700; background: #f8fafc; padding: 2px 8px; border-radius: 4px; border: 1px solid #e2e8f0;"><?= $progress_percent ?>%</span>
                        </div>
                        <div style="width: 100%; background: #e2e8f0; height: 12px; border-radius: 6px; overflow: hidden; display: flex;">
                            <div style="width: <?= $progress_percent ?>%; background: <?= $metric_color ?>; height: 100%; border-radius: 6px; transition: width 0.4s ease;"></div>
                        </div>
                    </div>
                    <p style="font-size: 12px; color: #64748b; font-style: italic; margin-top: 5px;">
                        * To complete or adjust your profile, please click the "Enroll Units" option in the control block or side index.
                    </p>
                </div>

                <!-- Comprehensive Structural Historical Metrics Card Summary -->
                <div class="section" style="margin-bottom:0;">
                    <h2>Cumulative Academic & Registration Metrics</h2>
                    <div class="summary-mini-grid" style="grid-template-columns: repeat(2, 1fr); margin-bottom: 0; background: transparent; border: none; padding: 10px 0 0 0; gap: 20px;">
                        <div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 15px; border-radius: 8px; display: flex; align-items: center; gap: 15px;">
                            <i class="fa fa-graduation-cap" style="font-size: 24px; color: #475569; width: 30px; text-align: center;"></i>
                            <div>
                                <span class="mini-stat-label" style="display:block;">Total Semesters Active</span>
                                <span class="mini-stat-val" style="font-size: 22px; color:#1e293b;"><?= $total_semesters_cnt ?> Semesters</span>
                            </div>
                        </div>
                        <div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 15px; border-radius: 8px; display: flex; align-items: center; gap: 15px;">
                            <i class="fa fa-book-bookmark" style="font-size: 24px; color: #0284c7; width: 30px; text-align: center;"></i>
                            <div>
                                <span class="mini-stat-label" style="display:block;">Total Units Registered</span>
                                <span class="mini-stat-val" style="font-size: 22px; color:#0284c7;"><?= $total_registered_cnt ?> Units</span>
                            </div>
                        </div>
                        <div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 15px; border-radius: 8px; display: flex; align-items: center; gap: 15px;">
                            <i class="fa fa-file-lines" style="font-size: 24px; color: #16a34a; width: 30px; text-align: center;"></i>
                            <div>
                                <span class="mini-stat-label" style="display:block;">Total Units Examined</span>
                                <span class="mini-stat-val" style="font-size: 22px; color:#16a34a;"><?= $total_exam_cnt ?> Papers</span>
                            </div>
                        </div>
                        <div style="background: #f8fafc; border: 1px solid #e2e8f0; padding: 15px; border-radius: 8px; display: flex; align-items: center; gap: 15px;">
                            <i class="fa fa-triangle-exclamation" style="font-size: 24px; color: #dc2626; width: 30px; text-align: center;"></i>
                            <div>
                                <span class="mini-stat-label" style="display:block;">Total Supplementary</span>
                                <!-- Grammar Corrective Optimization (Fix 1): Singular/Plural Expression String logic mapping -->
                                <span class="mini-stat-val" style="font-size: 22px; color:#dc2626;"><?= $total_resits_cnt ?> <?= $total_resits_cnt === 1 ? 'Resit' : 'Resits' ?></span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Recent Activity Feed Box with Advanced State Resolvers -->
                <div class="section" style="margin-bottom:0;">
                    <h2>Recent Administrative Activity Log</h2>
                    <div style="display: flex; flex-direction: column; gap: 12px; margin-top: 5px;">
                        <?php if ($db_last_action_type === 'RESIT_REGISTRATION'): ?>
                            <div style="display: flex; align-items: flex-start; gap: 12px; font-size: 13.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 10px;">
                                <span style="color:#b91c1c; background:#fee2e2; padding:4px 8px; border-radius:4px; font-weight:bold; font-size:11px;">⚠ RESIT_MODIFICATION</span>
                                <div>
                                    <p style="color:#1e293b; font-weight:500;">Supplementary module addition request logged</p>
                                    <span style="font-size:11px; color:#64748b;">Invoice verification generated: KES 2,000 billed to profile account.</span>
                                </div>
                            </div>
                        <?php elseif ($db_last_action_type === 'REGULAR_REGISTRATION'): ?>
                            <div style="display: flex; align-items: flex-start; gap: 12px; font-size: 13.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 10px;">
                                <span style="color:#0284c7; background:#e0f2fe; padding:4px 8px; border-radius:4px; font-weight:bold; font-size:11px;">✔ CURRICULUM_ENROLL</span>
                                <div>
                                    <p style="color:#1e293b; font-weight:500;">Core operational class modules checked and synchronized</p>
                                    <span style="font-size:11px; color:#64748b;">Academic curriculum mapping complete for active session criteria rows.</span>
                                </div>
                            </div>
                        <?php endif; ?>
                        
                        <div style="display: flex; align-items: flex-start; gap: 12px; font-size: 13.5px; border-bottom: 1px solid #f1f5f9; padding-bottom: 10px;">
                            <span style="color:#16a34a; background:#dcfce7; padding:4px 8px; border-radius:4px; font-weight:bold; font-size:11px;">✔ CURRENT_TERM</span>
                            <div>
                                <p style="color:#1e293b; font-weight:500;">Synced active curriculum matrix profiles</p>
                                <span style="font-size:11px; color:#64748b;">Current Active Term Scope Session: <?= htmlspecialchars($active_semester_title) ?></span>
                            </div>
                        </div>
                        <div style="display: flex; align-items: flex-start; gap: 12px; font-size: 13.5px; padding-bottom: 2px;">
                            <span style="color:#475569; background:#e2e8f0; padding:4px 8px; border-radius:4px; font-weight:bold; font-size:11px;">✔ LAST_MODIFIED</span>
                            <div>
                                <p style="color:#1e293b; font-weight:500;">Last account record state structural update commit</p>
                                <span style="font-size:11px; color:#64748b;">Database Timestamp Trace: <?= $display_activity_time ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Column Sidebar Content Section Block -->
            <div style="display: flex; flex-direction: column; gap: 25px;">
                
                <!-- Quick Student Summary Bio Card Profile -->
                <div class="section" style="margin-bottom: 0; background: #fafafa; border: 1px solid #e2e8f0;">
                    <h2 style="border-bottom: 1px solid #e2e8f0; padding-bottom: 8px;">Student Verification</h2>
                    <div style="font-size:13px; display:flex; flex-direction:column; gap:12px; margin-top:5px;">
                        <div>
                            <span style="color: #64748b; text-transform: uppercase; font-size: 11px; font-weight: 600; display:block; margin-bottom: 2px;">Admission Number</span>
                            <strong style="color: #0f172a; font-family: monospace; font-size:14px;"><?= htmlspecialchars($student['admission_no']) ?></strong>
                        </div>
                        <div>
                            <span style="color: #64748b; text-transform: uppercase; font-size: 11px; font-weight: 600; display:block; margin-bottom: 2px;">Academic Programme Plane</span>
                            <strong style="color: #0f172a; font-weight:500; line-height: 1.4; display:block;"><?= htmlspecialchars($student['programme_title']) ?></strong>
                        </div>
                        <!-- Academic Standing Structural Realization (Fix 5) -->
                        <div>
                            <span style="color: #64748b; text-transform: uppercase; font-size: 11px; font-weight: 600; display:block; margin-bottom: 2px;">Academic Standing</span>
                            <strong style="color: #16a34a; font-weight:600; display:flex; align-items:center; gap:5px;">
                                <i class="fa fa-circle-check" style="font-size:11px;"></i> Good Standing
                            </strong>
                        </div>
                        <!-- Last Registration Data Injection Point (Fix 3) -->
                        <div style="border-top: 1px dashed #cbd5e1; padding-top: 10px; margin-top: 2px;">
                            <span style="color: #475569; font-size: 12px; display:block;">
                                <i class="far fa-calendar-check" style="color: #0ea5d9; margin-right:4px;"></i> 
                                Last Registration: <strong><?= $display_last_reg_str ?></strong>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Dedicated Institutional Portal Quick Links Nav Panel -->
                <div class="section" style="margin-bottom:0;">
                    <h2>Quick Links Navigation</h2>
                    <div style="display:flex; flex-direction:column; gap:10px; margin-top:5px;">
                        <a href="?page=register" style="display:flex; align-items:center; justify-content:space-between; text-decoration:none; background:#0ea5d9; color:#fff; padding:11px 16px; border-radius:6px; font-size:13.5px; font-weight:500; transition:opacity 0.2s;" onmouseover="this.style.opacity='0.9'" onmouseout="this.style.opacity='1'">
                            <span><i class="fa fa-edit" style="width:20px;"></i> Enroll Regular Units</span>
                            <i class="fa fa-chevron-right" style="font-size:11px;"></i>
                        </a>
                        <a href="?page=register_resit" style="display:flex; align-items:center; justify-content:space-between; text-decoration:none; background:#e67e22; color:#fff; padding:11px 16px; border-radius:6px; font-size:13.5px; font-weight:500; transition:opacity 0.2s;" onmouseover="this.style.opacity='0.9'" onmouseout="this.style.opacity='1'">
                            <span><i class="fa fa-triangle-exclamation" style="width:20px;"></i> Register Exam Resits</span>
                            <i class="fa fa-chevron-right" style="font-size:11px;"></i>
                        </a>
                        <a href="?page=history" style="display:flex; align-items:center; justify-content:space-between; text-decoration:none; background:#f1f5f9; color:#334155; border:1px solid #cbd5e1; padding:11px 16px; border-radius:6px; font-size:13.5px; font-weight:500; transition:background 0.2s;" onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f1f5f9'">
                            <span><i class="fa fa-book" style="width:20px; color:#0ea5d9;"></i> Academic History Log</span>
                            <i class="fa fa-chevron-right" style="font-size:11px; color:#64748b;"></i>
                        </a>
                        <a href="?page=profile" style="display:flex; align-items:center; justify-content:space-between; text-decoration:none; background:#f1f5f9; color:#334155; border:1px solid #cbd5e1; padding:11px 16px; border-radius:6px; font-size:13.5px; font-weight:500; transition:background 0.2s;" onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f1f5f9'">
                            <span><i class="fa fa-user" style="width:20px; color:#0ea5d9;"></i> Personal Account Profile</span>
                            <i class="fa fa-chevron-right" style="font-size:11px; color:#64748b;"></i>
                        </a>
                    </div>
                </div>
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
                <label>Financial Account Status Balance</label><div style="font-weight:bold; color:#0ea5d9;">KES <?= number_format($fee_bal, 2) ?></div>
            </div>
        </div>
    <?php } ?>

    <?php if($page=='missing_marks'){ ?>
        <iframe
            src="missing%20marks/student_missing_marks.php?embedded=1"
            title="Missing Marks Request"
            style="width:100%; min-height:1280px; border:0; display:block; border-radius:12px; background:#f4f7fb;"
        ></iframe>
    <?php } ?>

    <?php if($page=='august_2026_exam_verification'){ ?>
        <iframe
            src="current_registration_edit_requests.php?embedded=1"
            title="August 2026 Exam Verification"
            style="width:100%; min-height:1180px; border:0; display:block; border-radius:12px; background:#f4f7fb;"
        ></iframe>
    <?php } ?>

    <?php if($page=='register_resit'){ ?>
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
    <?php } ?>

    <?php if($page=='register'){ ?>
        <div class="section" style="border-top: 4px solid #0ea5d9;">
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

        /* Compute real-time global values for page analytics */
        $total_semesters_cnt = 0;
        $total_registered_cnt = 0;
        $total_exam_cnt = 0;
        $total_resits_cnt = 0;

        $calc_stmt = $conn->prepare("SELECT module_registered, module_to_be_examined FROM student_module WHERE admission_no = ?");
        $calc_stmt->bind_param("s", $admission_no);
        $calc_stmt->execute();
        $calc_res = $calc_stmt->get_result();
        $total_semesters_cnt = $calc_res->num_rows;

        while($c_row = $calc_res->fetch_assoc()) {
            $r_arr = array_filter(explode('|', $c_row['module_registered'] ?? ''));
            $e_arr = array_filter(explode('|', $c_row['module_to_be_examined'] ?? ''));
            
            $total_registered_cnt += count($r_arr);
            $total_exam_cnt += count($e_arr);
            
            foreach($e_arr as $e_u) {
                if(!in_array($e_u, $r_arr)) {
                    $total_resits_cnt++;
                }
            }
        }
    ?>
        <div class="section" style="border-top: 4px solid #0ea5d9;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:25px; flex-wrap: wrap; gap: 15px;">
                <div>
                    <h2 style="margin:0; border:none; padding:0;">Unit Registration & Examination History</h2>
                    <p style="font-size:12px; color:#666;">Historical log of your registered units and examination status compiled across semesters</p>
                </div>
                <div>
                    <select onchange="location = '?page=history&history_semester=' + encodeURIComponent(this.value);" style="padding:8px 14px; border:1px solid #ccc; border-radius:6px; font-size:13px; font-weight:600; cursor:pointer; background:#fff; color:#0ea5d9; box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-right: 8px;">
                        <option value="all" <?= $history_semester_filter == 'all' ? 'selected' : '' ?>>All Historical Semesters</option>
                        <?php foreach($all_unique_semesters as $sem_date): ?>
                            <option value="<?= htmlspecialchars($sem_date) ?>" <?= $history_semester_filter == $sem_date ? 'selected' : '' ?>>
                                <?= htmlspecialchars($semesters_map[$sem_date] ?? $sem_date) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <a href="?export=excel&filter_semester=<?= urlencode($history_semester_filter) ?>" class="btn" style="margin:0; padding: 9px 16px; background: #2e7d32; text-decoration:none; font-size:13px;">
                        <i class="fas fa-file-excel"></i> Export Report
                    </a>
                </div>
            </div>

            <!-- Global Semester Summary Cards Row Grid -->
            <div class="summary-mini-grid">
                <div class="mini-stat-item">
                    <span class="mini-stat-label">Total Semesters</span>
                    <span class="mini-stat-val"><?= $total_semesters_cnt ?></span>
                </div>
                <div class="mini-stat-item">
                    <span class="mini-stat-label">Total Registered Units</span>
                    <span class="mini-stat-val" style="color: #0284c7;"><?= $total_registered_cnt ?></span>
                </div>
                <div class="mini-stat-item">
                    <span class="mini-stat-label">Total Exam Units</span>
                    <span class="mini-stat-val" style="color: #16a34a;"><?= $total_exam_cnt ?></span>
                </div>
                <div class="mini-stat-item">
                    <span class="mini-stat-label">Total Resit Units</span>
                    <span class="mini-stat-val" style="color: #dc2626;"><?= $total_resits_cnt ?></span>
                </div>
            </div>

            <!-- Core Accordion Semester Block Container -->
            <div style="margin-top: 20px;">
                <?php
                $hist_query_str = "SELECT * FROM student_module WHERE admission_no = ?";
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
                $hist_res = $stmt_hist->get_result();

                if ($hist_res->num_rows === 0) {
                    echo "<div class='notice' style='text-align:center; padding: 30px; background: #fff;'>No academic enrollment records found matching this semester filter.</div>";
                } else {
                    $is_first = true;
                    while($h_row = $hist_res->fetch_assoc()) {
                        $display_sem = $semesters_map[$h_row['semester']] ?? $h_row['semester'];
                        
                        $r_units = array_filter(explode('|', $h_row['module_registered'] ?? ''));
                        $e_units = array_filter(explode('|', $h_row['module_to_be_examined'] ?? ''));
                        
                        $sem_resits_cnt = 0;
                        foreach($e_units as $ex_u) {
                            if(!in_array($ex_u, $r_units)) { $sem_resits_cnt++; }
                        }
                        
                        // Human-friendly date logic sequence safely rendering database traces
                        $formatted_sync_date = 'N/A';
                        if(!empty($h_row['date_registered'])) {
                            $timestamp = strtotime($h_row['date_registered']);
                            $formatted_sync_date = date('d', $timestamp) . ' ' . date('M', $timestamp) . ' ' . date('Y, g:i A', $timestamp);
                        }

                        // First structural accordion entry stays open automatically for enhanced UX
                        $open_status = $is_first ? 'open' : '';
                        $is_first = false;
                        ?>
                        
                        <details class="semester-accordion" <?= $open_status ?>>
                            <summary>
                                <div class="semester-meta-trigger">
                                    <i class="fas fa-chevron-right"></i>
                                    <span class="semester-title-text"><?= htmlspecialchars($display_sem) ?></span>
                                </div>
                                <div class="semester-summary-badges">
                                    <span class="sem-badge-pill active-pill">Registered Units: <?= count($r_units) ?></span>
                                    <span class="sem-badge-pill" style="background:#e0f2fe; color:#0369a1; font-weight:600;">Exam Units: <?= count($e_units) ?></span>
                                    <?php if($sem_resits_cnt > 0): ?>
                                        <!-- Grammar Corrective Optimization (Fix 1) -->
                                        <span class="sem-badge-pill resit-pill"><?= $sem_resits_cnt === 1 ? '1 Resit' : $sem_resits_cnt . ' Resits' ?></span>
                                    <?php endif; ?>
                                </div>
                            </summary>
                            
                            <div class="accordion-body">
                                <div class="accordion-row-split">
                                    
                                    <!-- Column 1: Registered Regular Core Lecture Matrix -->
                                    <div class="accordion-col">
                                        <h5>Registered Core Modules</h5>
                                        <?php if(empty($r_units)): ?>
                                            <p style="color: #94a3b8; font-style: italic; font-size: 13px; padding: 5px 0;">No regular core course registrations recorded.</p>
                                        <?php else: ?>
                                            <div class="compact-unit-columns">
                                                <?php foreach($r_units as $u): 
                                                    $u_name = $modules_lookup[$u] ?? 'Course Unit Module';
                                                ?>
                                                    <div class="compact-unit-card" title="<?= htmlspecialchars($u_name) ?>">
                                                        <span class="c-code"><?= htmlspecialchars($u) ?></span>
                                                        <span class="c-name"><?= htmlspecialchars($u_name) ?></span>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    
                                    <!-- Column 2: Final Registered Examination Traces -->
                                    <div class="accordion-col">
                                        <h5>Exams Registered</h5>
                                        <?php if(empty($e_units)): ?>
                                            <p style="color: #94a3b8; font-style: italic; font-size: 13px; padding: 5px 0;">No individual examination papers registered.</p>
                                        <?php else: ?>
                                            <div class="compact-unit-columns">
                                                <?php foreach($e_units as $u): 
                                                    $u_name = $modules_lookup[$u] ?? 'Course Unit Module';
                                                    $is_resit = !in_array($u, $r_units);
                                                ?>
                                                    <div class="compact-unit-card <?= $is_resit ? 'resit-card' : '' ?>" title="<?= htmlspecialchars($u_name) ?>">
                                                        <span class="c-code"><?= htmlspecialchars($u) ?></span>
                                                        <span class="c-name"><?= htmlspecialchars($u_name) ?></span>
                                                        <?php if($is_resit): ?>
                                                            <span class="resit-indicator">Resit</span>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    
                                </div>
                                
                                <div class="accordion-footer-meta">
                                    <span><i class="far fa-calendar-check"></i> Session Scope Group: <strong><?= htmlspecialchars($h_row['semester']) ?></strong></span>
                                    <span><i class="far fa-clock"></i> Date Synchronized: <strong><?= htmlspecialchars($formatted_sync_date) ?></strong></span>
                                </div>
                            </div>
                        </details>
                        
                        <?php
                    }
                }
                ?>
            </div>
        </div>
    <?php } ?>
    </div>
</div>

</body>
</html>
