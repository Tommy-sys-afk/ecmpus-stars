<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

// Security Gate
if (!isset($_SESSION['user_type']) || $_SESSION['user_type'] !== 'admin' || !isset($_SESSION['admin_logged_in'])) {
    if (isset($_GET['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'message' => 'Unauthorized access. Session expired.']);
        exit();
    }
    header("Location: login.php");
    exit();
}

// Helpers
function sm_h($val) {
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function sm_json($payload, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit();
}

// --------------------------------------------------------------------------
// AJAX BACKEND ENDPOINTS & API ROUTER
// --------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // 1. Fetch Departments by School/Faculty Code
    if ($action === 'get_departments') {
        $faculty_code = trim($_POST['faculty_code'] ?? '');
        $dept_stmt = $conn->prepare("
            SELECT d.dept_id, d.dept_name 
            FROM departments d 
            JOIN faculty f ON d.faculty_id = f.id 
            WHERE f.code = ? OR d.faculty_id = ?
            ORDER BY d.dept_name ASC
        ");
        $dept_stmt->bind_param("ss", $faculty_code, $faculty_code);
        $dept_stmt->execute();
        $res = $dept_stmt->get_result();
        $departments = [];
        while ($row = $res->fetch_assoc()) {
            $departments[] = $row;
        }
        sm_json(['ok' => true, 'departments' => $departments]);
    }

    // 2. Fetch Programmes by Department ID
    if ($action === 'get_programmes') {
        $dept_id = intval($_POST['dept_id'] ?? 0);
        $faculty_code = trim($_POST['faculty_code'] ?? '');
        
        if ($dept_id > 0) {
            $prog_stmt = $conn->prepare("
                SELECT p.id, p.code, p.name, p.fee_per_module 
                FROM programme p 
                WHERE p.id IN (SELECT DISTINCT programme_id FROM departments WHERE dept_id = ?)
                   OR p.school_id = (SELECT faculty_id FROM departments WHERE dept_id = ? LIMIT 1)
                   OR p.faculty_code = ?
                ORDER BY p.name ASC
            ");
            $prog_stmt->bind_param("iis", $dept_id, $dept_id, $faculty_code);
        } else {
            $prog_stmt = $conn->prepare("
                SELECT p.id, p.code, p.name, p.fee_per_module 
                FROM programme p 
                WHERE p.faculty_code = ? 
                ORDER BY p.name ASC
            ");
            $prog_stmt->bind_param("s", $faculty_code);
        }
        
        $prog_stmt->execute();
        $res = $prog_stmt->get_result();
        $programmes = [];
        while ($row = $res->fetch_assoc()) {
            $programmes[] = $row;
        }
        sm_json(['ok' => true, 'programmes' => $programmes]);
    }

    // 3. Fetch Programme Details & Options
    if ($action === 'get_programme_info') {
        $programme_id = intval($_POST['programme_id'] ?? 0);
        $prog_stmt = $conn->prepare("SELECT id, code, name, fee_per_module, faculty_code FROM programme WHERE id = ? LIMIT 1");
        $prog_stmt->bind_param("i", $programme_id);
        $prog_stmt->execute();
        $prog = $prog_stmt->get_result()->fetch_assoc();

        $opt_stmt = $conn->prepare("SELECT id, code, name FROM programme_option WHERE programme_id = ? ORDER BY name ASC");
        $opt_stmt->bind_param("i", $programme_id);
        $opt_stmt->execute();
        $res = $opt_stmt->get_result();
        $options = [];
        while ($row = $res->fetch_assoc()) {
            $options[] = $row;
        }

        sm_json(['ok' => true, 'programme' => $prog, 'options' => $options]);
    }

    // 4. Fetch Modules for Programme & Semester
    if ($action === 'get_modules') {
        $programme_id = intval($_POST['programme_id'] ?? 0);
        $sem_val = trim($_POST['semester'] ?? '');
        
        $modules_stmt = $conn->prepare("
            SELECT code, name, type, year, semester, prerequisite 
            FROM programme_module 
            WHERE programme_id = ? AND on_offer = 1
            ORDER BY type ASC, code ASC
        ");
        $modules_stmt->bind_param("i", $programme_id);
        $modules_stmt->execute();
        $res = $modules_stmt->get_result();

        $core_modules = [];
        $elective_modules = [];

        while ($row = $res->fetch_assoc()) {
            $type_upper = strtoupper(trim($row['type']));
            if (in_array($type_upper, ['CORE', 'C', 'COMPULSORY', 'REQUIRED'])) {
                $row['is_core'] = true;
                $core_modules[] = $row;
            } else {
                $row['is_core'] = false;
                $elective_modules[] = $row;
            }
        }

        sm_json(['ok' => true, 'core' => $core_modules, 'electives' => $elective_modules]);
    }

    // 5. Pre-Validation Duplicate Checks
    if ($action === 'check_duplicates') {
        $adm_no = trim($_POST['admission_no'] ?? '');
        $reg_index = intval($_POST['registration_index'] ?? 0);
        $id_passport = trim($_POST['id_passport'] ?? '');
        $inst_email = trim($_POST['institutional_email'] ?? '');
        $semester = trim($_POST['semester'] ?? '');

        $errors = [];

        // Check admission_no in student_new & student
        $stmt = $conn->prepare("SELECT admission_no FROM student_new WHERE admission_no = ? UNION SELECT admission_no FROM student WHERE admission_no = ?");
        $stmt->bind_param("ss", $adm_no, $adm_no);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            $errors[] = "Admission Number '<strong>" . sm_h($adm_no) . "</strong>' is already registered in the database.";
        }

        // Check registration_index
        if ($reg_index > 0) {
            $stmt = $conn->prepare("SELECT registration_index FROM student_new WHERE registration_index = ?");
            $stmt->bind_param("i", $reg_index);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $errors[] = "Registration Index '<strong>" . $reg_index . "</strong>' already exists.";
            }
        }

        // Check ID/Passport
        if (!empty($id_passport)) {
            $stmt = $conn->prepare("SELECT admission_no FROM student_new WHERE id_passport = ? UNION SELECT admission_no FROM student WHERE id = ?");
            $stmt->bind_param("ss", $id_passport, $id_passport);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $errors[] = "ID / Passport Number '<strong>" . sm_h($id_passport) . "</strong>' is already linked to another student.";
            }
        }

        // Check Institutional Email
        if (!empty($inst_email)) {
            $stmt = $conn->prepare("SELECT admission_no FROM student_new WHERE institutional_email = ?");
            $stmt->bind_param("s", $inst_email);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $errors[] = "Institutional Email '<strong>" . sm_h($inst_email) . "</strong>' already exists.";
            }
        }

        // Check Duplicate Semester Registration in student_module
        if (!empty($adm_no) && !empty($semester)) {
            $stmt = $conn->prepare("SELECT id FROM student_module WHERE admission_no = ? AND semester = ?");
            $stmt->bind_param("ss", $adm_no, $semester);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                $errors[] = "Student '<strong>" . sm_h($adm_no) . "</strong>' is already registered for semester <strong>" . sm_h($semester) . "</strong>.";
            }
        }

        sm_json(['ok' => empty($errors), 'errors' => $errors]);
    }

    // 6. SAVE STUDENT TRANSACTION
    if ($action === 'save_student') {
        $adm_no = strtoupper(trim($_POST['admission_no'] ?? ''));
        $reg_index = intval($_POST['registration_index'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $gender = trim($_POST['gender'] ?? 'Male');
        $id_passport = trim($_POST['id_passport'] ?? '');
        $telephone = trim($_POST['telephone'] ?? '');
        $alt_telephone = trim($_POST['alternative_telephone'] ?? '0');
        $inst_email = trim($_POST['institutional_email'] ?? '');
        $personal_email = trim($_POST['personal_email'] ?? '');
        $postal_address = trim($_POST['postal_address'] ?? '');
        $city_country = trim($_POST['city_country'] ?? '');

        $programme_id = intval($_POST['programme_id'] ?? 0);
        $programme_name = trim($_POST['programme'] ?? '');
        $prog_option = trim($_POST['prog_option'] ?? '');
        $admission_form = trim($_POST['admission_form'] ?? '1');
        $entry_method = intval($_POST['entry_method'] ?? 1);
        $date_registered = trim($_POST['admission_date'] ?? date('Y-m-d'));
        $semester_date = trim($_POST['semester'] ?? date('Y-m-d'));
        $centre_id = intval($_POST['study_centre'] ?? 1);
        $is_active = intval($_POST['is_active'] ?? 1);

        $opening_balance = intval($_POST['opening_balance'] ?? 0);
        $commitment_date = trim($_POST['commitment_date'] ?? '28-02-2014');
        $cleared_to_register = intval($_POST['cleared_to_register'] ?? 0);

        $selected_modules = isset($_POST['selected_modules']) && is_array($_POST['selected_modules']) 
            ? $_POST['selected_modules'] 
            : [];

        $cost_per_module = intval($_POST['cost_per_unit'] ?? 0);
        $total_module_cost = count($selected_modules) * $cost_per_module;
        $total_fee_balance = $opening_balance + $total_module_cost;

        // Perform strict duplicate checks before transaction
        if (empty($adm_no) || empty($name) || $programme_id <= 0) {
            sm_json(['ok' => false, 'message' => 'Please fill in all mandatory student personal and academic fields.'], 422);
        }

        // Auto-generate Registration Index if 0
        if ($reg_index <= 0) {
            $max_q = $conn->query("SELECT MAX(registration_index) as max_idx FROM student_new");
            $max_idx = $max_q->fetch_assoc()['max_idx'] ?? 0;
            $reg_index = max(100, intval($max_idx) + 1);
        }

        // Validate duplicates
        $dup_chk = $conn->prepare("SELECT admission_no FROM student_new WHERE admission_no = ? OR id_passport = ? OR (institutional_email != '' AND institutional_email = ?)");
        $dup_chk->bind_param("sss", $adm_no, $id_passport, $inst_email);
        $dup_chk->execute();
        if ($dup_chk->get_result()->num_rows > 0) {
            sm_json(['ok' => false, 'message' => 'Admission Number, ID/Passport, or Institutional Email already exists in records.'], 422);
        }

        // Form piped modules string
        $clean_modules = array_map(function($m) { return trim(str_replace('|', '', $m)); }, $selected_modules);
        $module_str = implode('|', array_filter($clean_modules));

        // BEGIN DATABASE TRANSACTION
        $conn->begin_transaction();

        try {
            // 1. Insert into student_new
            $id_card_val = '1';
            $reason_not_active = null;

            $stmt_sn = $conn->prepare("
                INSERT INTO student_new (
                    registration_index, admission_no, programme_id, programme, prog_option,
                    name, gender, id_passport, telephone, alternative_telephone,
                    institutional_email, personal_email, postal_address, city_country,
                    admission_form, id_card, entry_method, is_active, reason_not_active, date_registered
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt_sn->bind_param(
                "isisssssssssssssisss",
                $reg_index, $adm_no, $programme_id, $programme_name, $prog_option,
                $name, $gender, $id_passport, $telephone, $alt_telephone,
                $inst_email, $personal_email, $postal_address, $city_country,
                $admission_form, $id_card_val, $entry_method, $is_active, $reason_not_active, $date_registered
            );
            
            if (!$stmt_sn->execute()) {
                throw new Exception("student_new insertion failed: " . $stmt_sn->error);
            }

            // 2. Insert into student_fee_bal
            $last_action = 'NEW_STUDENT_REGISTERED';
            $last_action_details = 'Initial Registration & Module Assignment';

            $stmt_fb = $conn->prepare("
                INSERT INTO student_fee_bal (
                    adm_no, fee_bal, commitment_to_pay_date, cleared_to_register,
                    last_action, last_action_details
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmt_fb->bind_param("sisis", $adm_no, $total_fee_balance, $commitment_date, $cleared_to_register, $last_action, $last_action_details);
            
            if (!$stmt_fb->execute()) {
                throw new Exception("student_fee_bal insertion failed: " . $stmt_fb->error);
            }

            // 3. Insert into student_module (if modules selected or initial record)
            $module_examined = null;
            $module_deferred = null;
            $sat_exam = 0;
            $deferred = 0;
            $reason = null;

            $stmt_sm = $conn->prepare("
                INSERT INTO student_module (
                    admission_no, semester, module_registered, module_to_be_examined,
                    module_examined, module_deferred, module_cost, fee_bal,
                    centre_id, sat_exam, deferred, reason
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt_sm->bind_param(
                "ssssssiiiiss",
                $adm_no, $semester_date, $module_str, $module_str,
                $module_examined, $module_deferred, $total_module_cost, $total_fee_balance,
                $centre_id, $sat_exam, $deferred, $reason
            );

            if (!$stmt_sm->execute()) {
                throw new Exception("student_module insertion failed: " . $stmt_sm->error);
            }

            // Commit Transaction
            $conn->commit();

            sm_json([
                'ok' => true, 
                'message' => "Student <strong>" . sm_h($name) . "</strong> (" . sm_h($adm_no) . ") successfully registered and enrolled in " . count($selected_modules) . " module(s)!"
            ]);

        } catch (Exception $e) {
            $conn->rollback();
            sm_json(['ok' => false, 'message' => 'Transaction failed: ' . $e->getMessage()], 500);
        }
    }

    // 7. GET STUDENT PROFILE DETAILS
    if ($action === 'get_student_profile') {
        $adm_no = trim($_POST['admission_no'] ?? '');

        // Fetch student_new record
        $stmt = $conn->prepare("
            SELECT sn.*, p.code as prog_code, f.name as school_name, f.code as school_code, d.dept_name 
            FROM student_new sn 
            LEFT JOIN programme p ON sn.programme_id = p.id 
            LEFT JOIN faculty f ON p.faculty_code = f.code 
            LEFT JOIN departments d ON p.id = d.programme_id 
            WHERE sn.admission_no = ? 
            LIMIT 1
        ");
        $stmt->bind_param("s", $adm_no);
        $stmt->execute();
        $student = $stmt->get_result()->fetch_assoc();

        if (!$student) {
            // Fallback to table 'student' if historical record
            $stmt2 = $conn->prepare("SELECT admission_no, name, id as id_passport, telephone, programme FROM student WHERE admission_no = ? LIMIT 1");
            $stmt2->bind_param("s", $adm_no);
            $stmt2->execute();
            $student = $stmt2->get_result()->fetch_assoc();
        }

        // Fetch fee balance
        $stmt_fb = $conn->prepare("SELECT * FROM student_fee_bal WHERE adm_no = ? ORDER BY id DESC LIMIT 1");
        $stmt_fb->bind_param("s", $adm_no);
        $stmt_fb->execute();
        $fee_info = $stmt_fb->get_result()->fetch_assoc();

        // Fetch all module registration records
        $stmt_sm = $conn->prepare("SELECT * FROM student_module WHERE admission_no = ? ORDER BY semester DESC");
        $stmt_sm->bind_param("s", $adm_no);
        $stmt_sm->execute();
        $res_sm = $stmt_sm->get_result();
        $modules_history = [];
        while ($r = $res_sm->fetch_assoc()) {
            $modules_history[] = $r;
        }

        sm_json([
            'ok' => true,
            'student' => $student,
            'fee_info' => $fee_info,
            'modules_history' => $modules_history
        ]);
    }

    // 8. UPDATE STUDENT DETAILS (Preserves Module Registration History)
    if ($action === 'update_student') {
        $adm_no = trim($_POST['admission_no'] ?? '');
        $name = trim($_POST['name'] ?? '');
        $gender = trim($_POST['gender'] ?? 'Male');
        $id_passport = trim($_POST['id_passport'] ?? '');
        $telephone = trim($_POST['telephone'] ?? '');
        $alt_telephone = trim($_POST['alternative_telephone'] ?? '0');
        $inst_email = trim($_POST['institutional_email'] ?? '');
        $personal_email = trim($_POST['personal_email'] ?? '');
        $postal_address = trim($_POST['postal_address'] ?? '');
        $city_country = trim($_POST['city_country'] ?? '');
        $is_active = intval($_POST['is_active'] ?? 1);
        $reason_not_active = trim($_POST['reason_not_active'] ?? '');

        $fee_bal = intval($_POST['fee_bal'] ?? 0);
        $commitment_date = trim($_POST['commitment_to_pay_date'] ?? '28-02-2014');
        $cleared = intval($_POST['cleared_to_register'] ?? 0);

        if (empty($adm_no) || empty($name)) {
            sm_json(['ok' => false, 'message' => 'Admission Number and Name are required.'], 422);
        }

        $conn->begin_transaction();

        try {
            // Update student_new
            $stmt = $conn->prepare("
                UPDATE student_new 
                SET name = ?, gender = ?, id_passport = ?, telephone = ?, alternative_telephone = ?,
                    institutional_email = ?, personal_email = ?, postal_address = ?, city_country = ?,
                    is_active = ?, reason_not_active = ?
                WHERE admission_no = ?
            ");
            $stmt->bind_param("ssssssssisss", $name, $gender, $id_passport, $telephone, $alt_telephone, $inst_email, $personal_email, $postal_address, $city_country, $is_active, $reason_not_active, $adm_no);
            $stmt->execute();

            // Update student (if exists)
            $stmt_s = $conn->prepare("UPDATE student SET name = ?, telephone = ?, id = ? WHERE admission_no = ?");
            $stmt_s->bind_param("ssss", $name, $telephone, $id_passport, $adm_no);
            $stmt_s->execute();

            // Update student_fee_bal
            $stmt_fb = $conn->prepare("
                UPDATE student_fee_bal 
                SET fee_bal = ?, commitment_to_pay_date = ?, cleared_to_register = ?, last_action = 'ADMIN_UPDATE', last_action_details = 'Updated bio and fee parameters'
                WHERE adm_no = ?
            ");
            $stmt_fb->bind_param("isis", $fee_bal, $commitment_date, $cleared, $adm_no);
            $stmt_fb->execute();

            $conn->commit();
            sm_json(['ok' => true, 'message' => "Student details for <strong>" . sm_h($adm_no) . "</strong> updated successfully!"]);

        } catch (Exception $e) {
            $conn->rollback();
            sm_json(['ok' => false, 'message' => 'Update failed: ' . $e->getMessage()], 500);
        }
    }

    // 9. TOGGLE STUDENT STATUS
    if ($action === 'toggle_status') {
        $adm_no = trim($_POST['admission_no'] ?? '');
        $new_status = intval($_POST['status'] ?? 0);
        $reason = trim($_POST['reason'] ?? ($new_status === 1 ? 'Reactivated by Admin' : 'Deactivated by Admin'));

        $stmt = $conn->prepare("UPDATE student_new SET is_active = ?, reason_not_active = ? WHERE admission_no = ?");
        $stmt->bind_param("iss", $new_status, $reason, $adm_no);
        $stmt->execute();

        sm_json(['ok' => true, 'message' => "Status for student " . sm_h($adm_no) . " updated."]);
    }
}

// --------------------------------------------------------------------------
// DATA FETCHERS FOR INITIAL VIEW RENDERING
// --------------------------------------------------------------------------
$sub = preg_replace('/[^a-z_]/', '', $_GET['sub'] ?? 'dashboard');

// Fetch Schools/Faculties
$faculties_res = $conn->query("SELECT id, code, name FROM faculty ORDER BY name ASC");
$faculties = [];
while ($f = $faculties_res->fetch_assoc()) {
    $faculties[] = $f;
}

// Fetch Semesters
$semesters_res = $conn->query("SELECT start_date, description, academic_year, current FROM semester ORDER BY start_date DESC");
$semesters = [];
while ($s = $semesters_res->fetch_assoc()) {
    $semesters[] = $s;
}

// Fetch Study Centres
$centres_res = $conn->query("SELECT id, name, location FROM parametric_centre ORDER BY name ASC");
$centres = [];
while ($c = $centres_res->fetch_assoc()) {
    $centres[] = $c;
}

// Auto Registration Index Calculation
$max_idx_q = $conn->query("SELECT MAX(registration_index) as max_idx FROM student_new");
$next_reg_index = intval($max_idx_q->fetch_assoc()['max_idx'] ?? 0) + 1;
if ($next_reg_index < 100) $next_reg_index = 250;

// Metric Dashboard Counters
$total_active_students = $conn->query("SELECT COUNT(*) as cnt FROM student_new WHERE is_active = 1")->fetch_assoc()['cnt'] ?? 0;
$total_inactive_students = $conn->query("SELECT COUNT(*) as cnt FROM student_new WHERE is_active = 0")->fetch_assoc()['cnt'] ?? 0;
$total_fees_sum = $conn->query("SELECT SUM(fee_bal) as total FROM student_fee_bal")->fetch_assoc()['total'] ?? 0;
$total_sem_registrations = $conn->query("SELECT COUNT(DISTINCT admission_no) as cnt FROM student_module")->fetch_assoc()['cnt'] ?? 0;

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Student Management Console</title>
<!-- Google Fonts & Font Awesome 6 -->
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<!-- SweetAlert2 -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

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
    --danger: #ef4444;
    --warning: #e5941a;
    --card-bg: #ffffff;
}

* { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Inter', sans-serif; }
body { background: var(--shell); color: var(--ink); font-size: 14px; min-height: 100vh; padding: 20px; }

/* Submenu Local Navigation Bar */
.sub-navbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    background: #ffffff;
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 12px 20px;
    margin-bottom: 24px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.04);
}

.sub-nav-brand {
    display: flex;
    align-items: center;
    gap: 12px;
}
.sub-nav-brand i {
    font-size: 22px;
    color: var(--blue);
}
.sub-nav-brand h2 {
    font-size: 18px;
    font-weight: 700;
    color: var(--ink);
}

.sub-nav-links {
    display: flex;
    gap: 8px;
    list-style: none;
}
.sub-nav-links a {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 8px 16px;
    border-radius: 8px;
    color: var(--muted);
    font-size: 13px;
    font-weight: 600;
    text-decoration: none;
    transition: all 0.2s ease;
}
.sub-nav-links a:hover, .sub-nav-links a.active {
    background: var(--blue);
    color: #ffffff;
}

/* Metric Cards */
.metrics-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 20px;
    margin-bottom: 25px;
}
.metric-card {
    background: var(--card-bg);
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.02);
    display: flex;
    align-items: center;
    gap: 16px;
}
.metric-icon {
    width: 50px;
    height: 50px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
}
.metric-card.blue .metric-icon { background: #e0f2fe; color: var(--blue); }
.metric-card.green .metric-icon { background: #dcfce7; color: var(--success); }
.metric-card.orange .metric-icon { background: #fef3c7; color: var(--warning); }
.metric-card.purple .metric-icon { background: #f3e8ff; color: #a855f7; }

.metric-info p { font-size: 12px; color: var(--muted); font-weight: 600; text-transform: uppercase; margin-bottom: 4px; }
.metric-info h3 { font-size: 24px; font-weight: 800; color: var(--ink); }

/* Containers & Panels */
.card-panel {
    background: var(--card-bg);
    border: 1px solid var(--line);
    border-radius: 12px;
    padding: 24px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.03);
    margin-bottom: 25px;
}
.card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-bottom: 1px solid var(--line);
    padding-bottom: 16px;
    margin-bottom: 20px;
}
.card-title {
    font-size: 16px;
    font-weight: 700;
    color: var(--blue-dark);
    display: flex;
    align-items: center;
    gap: 8px;
}

/* Multi-Step Wizard Tabs */
.wizard-steps {
    display: flex;
    justify-content: space-between;
    margin-bottom: 30px;
    position: relative;
}
.wizard-steps::before {
    content: '';
    position: absolute;
    top: 20px;
    left: 40px;
    right: 40px;
    height: 3px;
    background: var(--line);
    z-index: 1;
}
.step-item {
    position: relative;
    z-index: 2;
    background: var(--card-bg);
    padding: 0 10px;
    text-align: center;
    cursor: pointer;
}
.step-number {
    width: 42px;
    height: 42px;
    border-radius: 50%;
    background: var(--shell);
    border: 2px solid var(--line);
    color: var(--muted);
    font-weight: 700;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 8px;
    transition: all 0.25s ease;
}
.step-item.active .step-number {
    background: var(--blue);
    border-color: var(--blue);
    color: #ffffff;
    box-shadow: 0 0 0 4px rgba(14,165,217,0.2);
}
.step-item.completed .step-number {
    background: var(--success);
    border-color: var(--success);
    color: #ffffff;
}
.step-label {
    font-size: 12px;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
}
.step-item.active .step-label { color: var(--blue-dark); }

/* Form Fields */
.form-grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 18px; }
.form-grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 18px; }
.form-grid-4 { display: grid; grid-template-columns: repeat(4, 1fr); gap: 18px; }

.form-group { display: flex; flex-direction: column; gap: 6px; }
.form-group label {
    font-size: 11px;
    font-weight: 800;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.form-control, .form-select {
    width: 100%;
    height: 42px;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
    background: #ffffff;
    color: var(--ink);
    font-size: 13px;
    outline: none;
    transition: border-color 0.2s, box-shadow 0.2s;
}
.form-control:focus, .form-select:focus {
    border-color: var(--blue);
    box-shadow: 0 0 0 3px rgba(14,165,217,0.15);
}
.form-control[readonly] { background: var(--shell); color: var(--muted); font-weight: 600; }

/* Buttons */
.btn-sys {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 10px 20px;
    border: none;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
    transition: all 0.2s ease;
}
.btn-primary { background: var(--blue); color: #ffffff; }
.btn-primary:hover { background: var(--blue-dark); }
.btn-secondary { background: #e2e8f0; color: #334155; }
.btn-secondary:hover { background: #cbd5e1; }
.btn-success { background: var(--success); color: #ffffff; }
.btn-success:hover { background: #16a34a; }
.btn-danger { background: var(--danger); color: #ffffff; }
.btn-danger:hover { background: #dc2626; }

/* Tables */
.table-responsive { width: 100%; overflow-x: auto; border: 1px solid var(--line); border-radius: 10px; }
.table-custom { width: 100%; border-collapse: collapse; background: #ffffff; font-size: 13px; }
.table-custom th {
    background: #f8fafc;
    color: var(--muted);
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    padding: 12px 14px;
    border-bottom: 2px solid var(--line);
    text-align: left;
}
.table-custom td {
    padding: 12px 14px;
    border-bottom: 1px solid var(--line);
    vertical-align: middle;
    color: var(--ink);
}
.table-custom tr:hover { background: #f8fafc; }

/* Status Badges */
.badge-status {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
}
.badge-active { background: #dcfce7; color: #15803d; }
.badge-inactive { background: #fee2e2; color: #b91c1c; }
.badge-core { background: #e0f2fe; color: #0369a1; }
.badge-elective { background: #fef3c7; color: #b45309; }

/* Modal Backdrop */
.modal-backdrop {
    position: fixed;
    top: 0; left: 0; right: 0; bottom: 0;
    background: rgba(15, 23, 42, 0.6);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 999;
    padding: 20px;
}
.modal-backdrop.show { display: flex; }
.modal-content {
    background: #ffffff;
    border-radius: 14px;
    width: 100%;
    max-width: 900px;
    max-height: 90vh;
    overflow-y: auto;
    box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
}
.modal-header {
    padding: 20px 24px;
    border-bottom: 1px solid var(--line);
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.modal-body { padding: 24px; }
.modal-footer { padding: 16px 24px; border-top: 1px solid var(--line); display: flex; justify-content: flex-end; gap: 10px; }

@media (max-width: 992px) {
    .metrics-grid, .form-grid-4, .form-grid-3 { grid-template-columns: 1fr 1fr; }
}
@media (max-width: 576px) {
    .metrics-grid, .form-grid-4, .form-grid-3, .form-grid-2 { grid-template-columns: 1fr; }
    .sub-navbar { flex-direction: column; align-items: flex-start; gap: 12px; }
    .wizard-steps { flex-wrap: wrap; gap: 10px; }
}
</style>
</head>
<body>

<!-- SUB NAVIGATION BAR -->
<div class="sub-navbar">
    <div class="sub-nav-brand">
        <i class="fa-solid fa-graduation-cap"></i>
        <h2>Student Management Console</h2>
    </div>
    <ul class="sub-nav-links">
        <li><a href="?sub=dashboard" class="<?= $sub==='dashboard'?'active':'' ?>"><i class="fa-solid fa-chart-pie"></i> Dashboard</a></li>
        <li><a href="?sub=add" class="<?= $sub==='add'?'active':'' ?>"><i class="fa-solid fa-user-plus"></i> Add Student</a></li>
        <li><a href="?sub=view" class="<?= $sub==='view'?'active':'' ?>"><i class="fa-solid fa-users-viewfinder"></i> View Students</a></li>
        <li><a href="?sub=fees" class="<?= $sub==='fees'?'active':'' ?>"><i class="fa-solid fa-wallet"></i> Student Fees</a></li>
        <li><a href="?sub=modules" class="<?= $sub==='modules'?'active':'' ?>"><i class="fa-solid fa-book-bookmark"></i> Module Registration</a></li>
        <li><a href="?sub=bulk_import" class="<?= $sub==='bulk_import'?'active':'' ?>"><i class="fa-solid fa-file-import"></i> Bulk Import</a></li>
    </ul>
</div>

<?php if ($sub === 'dashboard'): ?>
<!-- ==================================================================== -->
<!-- SUB 1: STUDENT MANAGEMENT DASHBOARD VIEW                            -->
<!-- ==================================================================== -->
<div class="metrics-grid">
    <div class="metric-card blue">
        <div class="metric-icon"><i class="fa-solid fa-user-check"></i></div>
        <div class="metric-info">
            <p>Active Students</p>
            <h3><?= number_format($total_active_students) ?></h3>
        </div>
    </div>
    <div class="metric-card green">
        <div class="metric-icon"><i class="fa-solid fa-building-columns"></i></div>
        <div class="metric-info">
            <p>Enrolled Semesters</p>
            <h3><?= number_format($total_sem_registrations) ?></h3>
        </div>
    </div>
    <div class="metric-card orange">
        <div class="metric-icon"><i class="fa-solid fa-money-check-dollar"></i></div>
        <div class="metric-info">
            <p>Total Fee Ledger</p>
            <h3>KSh <?= number_format($total_fees_sum) ?></h3>
        </div>
    </div>
    <div class="metric-card purple">
        <div class="metric-icon"><i class="fa-solid fa-user-slash"></i></div>
        <div class="metric-info">
            <p>Inactive / Suspended</p>
            <h3><?= number_format($total_inactive_students) ?></h3>
        </div>
    </div>
</div>

<div class="card-panel">
    <div class="card-header">
        <div class="card-title"><i class="fa-solid fa-rocket"></i> Quick Administrative Shortcuts</div>
    </div>
    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 15px;">
        <a href="?sub=add" class="btn-sys btn-primary" style="padding: 16px;"><i class="fa-solid fa-plus-circle"></i> Register New Student</a>
        <a href="?sub=view" class="btn-sys btn-secondary" style="padding: 16px;"><i class="fa-solid fa-search"></i> Search &amp; Filter Database</a>
        <a href="?sub=fees" class="btn-sys btn-secondary" style="padding: 16px;"><i class="fa-solid fa-receipt"></i> Update Fee Balances</a>
        <a href="?sub=modules" class="btn-sys btn-secondary" style="padding: 16px;"><i class="fa-solid fa-list-check"></i> View Unit Enrollments</a>
    </div>
</div>

<div class="card-panel">
    <div class="card-header">
        <div class="card-title"><i class="fa-solid fa-clock-rotate-left"></i> Recent Student Enrollments</div>
    </div>
    <div class="table-responsive">
        <table class="table-custom">
            <thead>
                <tr>
                    <th>Admission No</th>
                    <th>Index</th>
                    <th>Student Name</th>
                    <th>Programme</th>
                    <th>Gender</th>
                    <th>Registered Date</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $recent_q = $conn->query("SELECT admission_no, registration_index, name, programme, gender, date_registered, is_active FROM student_new ORDER BY date_registered DESC, registration_index DESC LIMIT 10");
                if ($recent_q->num_rows === 0):
                ?>
                    <tr><td colspan="7" style="text-align:center; color:var(--muted);">No student records found.</td></tr>
                <?php else: 
                    while ($r = $recent_q->fetch_assoc()):
                ?>
                    <tr>
                        <td><strong><?= sm_h($r['admission_no']) ?></strong></td>
                        <td><?= sm_h($r['registration_index']) ?></td>
                        <td><?= sm_h($r['name']) ?></td>
                        <td><?= sm_h($r['programme']) ?></td>
                        <td><?= sm_h($r['gender']) ?></td>
                        <td><?= sm_h($r['date_registered']) ?></td>
                        <td>
                            <span class="badge-status <?= $r['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                <?= $r['is_active'] ? 'Active' : 'Inactive' ?>
                            </span>
                        </td>
                    </tr>
                <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($sub === 'add'): ?>
<!-- ==================================================================== -->
<!-- SUB 2: MULTI-STEP ADD STUDENT FORM                                  -->
<!-- ==================================================================== -->
<div class="card-panel">
    <div class="card-header">
        <div class="card-title"><i class="fa-solid fa-user-plus"></i> New Student Admission &amp; Module Enrolment Engine</div>
    </div>

    <!-- Multi-Step Wizard Indicator -->
    <div class="wizard-steps">
        <div class="step-item active" id="stepIndicator1" onclick="switchStep(1)">
            <div class="step-number">1</div>
            <div class="step-label">Personal Info</div>
        </div>
        <div class="step-item" id="stepIndicator2" onclick="switchStep(2)">
            <div class="step-number">2</div>
            <div class="step-label">Academic Info</div>
        </div>
        <div class="step-item" id="stepIndicator3" onclick="switchStep(3)">
            <div class="step-number">3</div>
            <div class="step-label">Fees Setup</div>
        </div>
        <div class="step-item" id="stepIndicator4" onclick="switchStep(4)">
            <div class="step-number">4</div>
            <div class="step-label">Module Registration</div>
        </div>
    </div>

    <form id="addStudentForm" onsubmit="event.preventDefault(); submitStudentForm();">
        <!-- ==================== SECTION 1: PERSONAL INFO ==================== -->
        <div class="form-section" id="formSection1">
            <h4 style="color:var(--blue-dark); margin-bottom:15px; font-weight:700;"><i class="fa-solid fa-id-card"></i> Section 1: Personal Information</h4>
            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Admission Number *</label>
                    <input type="text" name="admission_no" id="admNoInput" placeholder="e.g. EL/BE/00001/2026" required class="form-control" style="text-transform:uppercase;">
                </div>
                <div class="form-group">
                    <label>Registration Index (Auto-Generated)</label>
                    <input type="number" name="registration_index" value="<?= $next_reg_index ?>" class="form-control" readonly>
                </div>
                <div class="form-group">
                    <label>Student Full Name *</label>
                    <input type="text" name="name" placeholder="e.g. John Doe" required class="form-control">
                </div>
            </div>

            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Gender *</label>
                    <select name="gender" class="form-select" required>
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>ID / Passport Number *</label>
                    <input type="text" name="id_passport" id="idPassportInput" placeholder="e.g. 34567890" required class="form-control">
                </div>
                <div class="form-group">
                    <label>Telephone *</label>
                    <input type="text" name="telephone" placeholder="e.g. 0712345678" required class="form-control">
                </div>
            </div>

            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Alternative Telephone</label>
                    <input type="text" name="alternative_telephone" placeholder="e.g. 0722001122" class="form-control">
                </div>
                <div class="form-group">
                    <label>Institutional Email</label>
                    <input type="email" name="institutional_email" id="instEmailInput" placeholder="e.g. student@student.maseno.ac.ke" class="form-control">
                </div>
                <div class="form-group">
                    <label>Personal Email *</label>
                    <input type="email" name="personal_email" placeholder="e.g. student@gmail.com" required class="form-control">
                </div>
            </div>

            <div class="form-grid-2" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Postal Address</label>
                    <input type="text" name="postal_address" placeholder="e.g. P.O. Box 333, Maseno" class="form-control">
                </div>
                <div class="form-group">
                    <label>City / Country *</label>
                    <input type="text" name="city_country" value="Kisumu - Kenya" required class="form-control">
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end;">
                <button type="button" class="btn-sys btn-primary" onclick="nextStep(2)">Next: Academic Info <i class="fa-solid fa-arrow-right"></i></button>
            </div>
        </div>

        <!-- ==================== SECTION 2: ACADEMIC INFO ==================== -->
        <div class="form-section" id="formSection2" style="display:none;">
            <h4 style="color:var(--blue-dark); margin-bottom:15px; font-weight:700;"><i class="fa-solid fa-graduation-cap"></i> Section 2: Academic Information</h4>
            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>School / Faculty *</label>
                    <select name="school_code" id="schoolSelect" class="form-select" onchange="loadDepartments()" required>
                        <option value="">-- Select School --</option>
                        <?php foreach ($faculties as $f): ?>
                            <option value="<?= sm_h($f['code']) ?>"><?= sm_h($f['name']) ?> (<?= sm_h($f['code']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Department *</label>
                    <select name="department_id" id="departmentSelect" class="form-select" onchange="loadProgrammes()" required>
                        <option value="">-- Select Department --</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Programme *</label>
                    <select name="programme_id" id="programmeSelect" class="form-select" onchange="loadProgrammeInfo()" required>
                        <option value="">-- Select Programme --</option>
                    </select>
                    <input type="hidden" name="programme" id="programmeNameInput">
                </div>
            </div>

            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Programme Option</label>
                    <select name="prog_option" id="progOptionSelect" class="form-select">
                        <option value="">-- Standard / No Option --</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Admission Form Reference</label>
                    <input type="text" name="admission_form" value="ADM-1" class="form-control">
                </div>
                <div class="form-group">
                    <label>Entry Method *</label>
                    <select name="entry_method" class="form-select" required>
                        <option value="1">1 - Direct Entry</option>
                        <option value="2">2 - Change of Mode of Study</option>
                        <option value="3">3 - Credit Transfer</option>
                    </select>
                </div>
            </div>

            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Admission Date *</label>
                    <input type="date" name="admission_date" value="<?= date('Y-m-d') ?>" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>Current Semester *</label>
                    <select name="semester" id="semesterSelect" class="form-select" onchange="loadModules()" required>
                        <?php foreach ($semesters as $s): ?>
                            <option value="<?= sm_h($s['start_date']) ?>" <?= $s['current'] ? 'selected' : '' ?>>
                                <?= sm_h($s['description']) ?> (<?= sm_h($s['start_date']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Study Centre *</label>
                    <select name="study_centre" class="form-select" required>
                        <?php foreach ($centres as $c): ?>
                            <option value="<?= $c['id'] ?>"><?= sm_h($c['name']) ?> (<?= sm_h($c['location']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-grid-2" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Student Status *</label>
                    <select name="is_active" class="form-select" required>
                        <option value="1">Active Student</option>
                        <option value="0">Inactive / Suspended</option>
                    </select>
                </div>
            </div>

            <div style="display:flex; justify-content:space-between;">
                <button type="button" class="btn-sys btn-secondary" onclick="switchStep(1)"><i class="fa-solid fa-arrow-left"></i> Previous</button>
                <button type="button" class="btn-sys btn-primary" onclick="nextStep(3)">Next: Fees Setup <i class="fa-solid fa-arrow-right"></i></button>
            </div>
        </div>

        <!-- ==================== SECTION 3: FEES ==================== -->
        <div class="form-section" id="formSection3" style="display:none;">
            <h4 style="color:var(--blue-dark); margin-bottom:15px; font-weight:700;"><i class="fa-solid fa-coins"></i> Section 3: Fees Setup</h4>
            <div class="form-grid-3" style="margin-bottom:18px;">
                <div class="form-group">
                    <label>Opening Fee Balance (KSh)</label>
                    <input type="number" name="opening_balance" id="openingBalanceInput" value="0" class="form-control" onchange="calculateSummary()">
                </div>
                <div class="form-group">
                    <label>Commitment To Pay Date</label>
                    <input type="text" name="commitment_date" value="28-02-2014" class="form-control">
                </div>
                <div class="form-group">
                    <label>Cleared To Register *</label>
                    <select name="cleared_to_register" class="form-select" required>
                        <option value="1">Yes - Cleared</option>
                        <option value="0">No - Pending Payment</option>
                    </select>
                </div>
            </div>

            <div style="display:flex; justify-content:space-between;">
                <button type="button" class="btn-sys btn-secondary" onclick="switchStep(2)"><i class="fa-solid fa-arrow-left"></i> Previous</button>
                <button type="button" class="btn-sys btn-primary" onclick="nextStep(4)">Next: Module Registration <i class="fa-solid fa-arrow-right"></i></button>
            </div>
        </div>

        <!-- ==================== SECTION 4: MODULE REGISTRATION ==================== -->
        <div class="form-section" id="formSection4" style="display:none;">
            <h4 style="color:var(--blue-dark); margin-bottom:15px; font-weight:700;"><i class="fa-solid fa-book-bookmark"></i> Section 4: Module Registration</h4>
            <p style="color:var(--muted); font-size:12px; margin-bottom:15px;">Core units are selected automatically. Select or deselect elective modules below.</p>

            <div class="table-responsive" style="margin-bottom:20px;">
                <table class="table-custom" id="modulesTable">
                    <thead>
                        <tr>
                            <th style="width:40px;">Select</th>
                            <th>Module Code</th>
                            <th>Module Name</th>
                            <th>Type</th>
                            <th>Year / Semester</th>
                        </tr>
                    </thead>
                    <tbody id="modulesTableBody">
                        <tr><td colspan="5" style="text-align:center; color:var(--muted);">Select Programme and Semester to load available modules.</td></tr>
                    </tbody>
                </table>
            </div>

            <!-- Real-Time Automated Calculations Box -->
            <div style="background:#f8fafc; border:2px solid var(--blue); border-radius:10px; padding:20px; margin-bottom:25px;">
                <h5 style="font-size:14px; font-weight:700; color:var(--ink); margin-bottom:12px;"><i class="fa-solid fa-calculator"></i> Automatic Fee &amp; Unit Summary</h5>
                <div class="form-grid-4">
                    <div>
                        <span style="display:block; font-size:11px; font-weight:700; color:var(--muted);">Registered Units</span>
                        <strong style="font-size:18px; color:var(--blue-dark);" id="summaryUnitCount">0</strong>
                    </div>
                    <div>
                        <span style="display:block; font-size:11px; font-weight:700; color:var(--muted);">Cost Per Unit</span>
                        <strong style="font-size:18px; color:var(--ink);" id="summaryCostPerUnit">KSh 0</strong>
                        <input type="hidden" name="cost_per_unit" id="costPerUnitInput" value="0">
                    </div>
                    <div>
                        <span style="display:block; font-size:11px; font-weight:700; color:var(--muted);">Total Module Cost</span>
                        <strong style="font-size:18px; color:var(--warning);" id="summaryTotalModuleCost">KSh 0</strong>
                    </div>
                    <div>
                        <span style="display:block; font-size:11px; font-weight:700; color:var(--muted);">Total Fee Balance</span>
                        <strong style="font-size:18px; color:var(--danger);" id="summaryTotalFeeBal">KSh 0</strong>
                    </div>
                </div>
            </div>

            <div style="display:flex; justify-content:space-between;">
                <button type="button" class="btn-sys btn-secondary" onclick="switchStep(3)"><i class="fa-solid fa-arrow-left"></i> Previous</button>
                <button type="submit" class="btn-sys btn-success" style="padding:12px 30px;"><i class="fa-solid fa-floppy-disk"></i> Save Student &amp; Register Modules</button>
            </div>
        </div>
    </form>
</div>

<?php elseif ($sub === 'view' || $sub === 'fees' || $sub === 'modules'): ?>
<!-- ==================================================================== -->
<!-- SUB 3, 4, 5: VIEW STUDENTS, FEES & MODULE REGISTRATIONS             -->
<!-- ==================================================================== -->
<div class="card-panel">
    <div class="card-header">
        <div class="card-title">
            <i class="fa-solid fa-table-list"></i> 
            <?= $sub==='fees'?'Student Fee Balances Ledger':($sub==='modules'?'Module Registration Records':'Student Directory') ?>
        </div>
        <a href="?sub=add" class="btn-sys btn-primary"><i class="fa-solid fa-plus"></i> Add New Student</a>
    </div>

    <!-- Filter Bar -->
    <form method="GET" style="display:flex; flex-wrap:wrap; gap:12px; margin-bottom:20px; background:#f8fafc; padding:16px; border-radius:10px; border:1px solid var(--line);">
        <input type="hidden" name="sub" value="<?= sm_h($sub) ?>">
        <div style="flex:2; min-width:200px;">
            <input type="text" name="search" value="<?= sm_h($_GET['search']??'') ?>" placeholder="Search Admission No, Name or ID..." class="form-control">
        </div>
        <div style="flex:1; min-width:140px;">
            <select name="school" class="form-select" onchange="this.form.submit()">
                <option value="">All Schools</option>
                <?php foreach ($faculties as $f): ?>
                    <option value="<?= sm_h($f['code']) ?>" <?= ($_GET['school']??'')===$f['code']?'selected':'' ?>><?= sm_h($f['code']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex:1; min-width:140px;">
            <select name="status" class="form-select" onchange="this.form.submit()">
                <option value="">All Statuses</option>
                <option value="1" <?= ($_GET['status']??'')==='1'?'selected':'' ?>>Active</option>
                <option value="0" <?= ($_GET['status']??'')==='0'?'selected':'' ?>>Inactive</option>
            </select>
        </div>
        <button type="submit" class="btn-sys btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
        <?php if (!empty($_GET['search']) || !empty($_GET['school']) || isset($_GET['status'])): ?>
            <a href="?sub=<?= sm_h($sub) ?>" class="btn-sys btn-secondary">Clear</a>
        <?php endif; ?>
    </form>

    <!-- Data Table -->
    <div class="table-responsive">
        <table class="table-custom">
            <thead>
                <tr>
                    <th>Admission No</th>
                    <th>Student Name</th>
                    <th>Programme</th>
                    <th>School</th>
                    <th>Fee Balance</th>
                    <th>Status</th>
                    <th style="text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $search_term = trim($_GET['search'] ?? '');
                $school_filter = trim($_GET['school'] ?? '');
                $status_filter = $_GET['status'] ?? '';

                $where_clauses = ["1=1"];
                $params = [];
                $types = "";

                if (!empty($search_term)) {
                    $where_clauses[] = "(sn.admission_no LIKE ? OR sn.name LIKE ? OR sn.id_passport LIKE ?)";
                    $st = "%$search_term%";
                    $params[] = $st; $params[] = $st; $params[] = $st;
                    $types .= "sss";
                }
                if (!empty($school_filter)) {
                    $where_clauses[] = "p.faculty_code = ?";
                    $params[] = $school_filter;
                    $types .= "s";
                }
                if ($status_filter !== '') {
                    $where_clauses[] = "sn.is_active = ?";
                    $params[] = intval($status_filter);
                    $types .= "i";
                }

                $where_sql = implode(" AND ", $where_clauses);
                $sql = "
                    SELECT sn.*, p.faculty_code, fb.fee_bal, fb.commitment_to_pay_date, fb.cleared_to_register 
                    FROM student_new sn 
                    LEFT JOIN programme p ON sn.programme_id = p.id 
                    LEFT JOIN student_fee_bal fb ON sn.admission_no = fb.adm_no 
                    WHERE $where_sql 
                    ORDER BY sn.date_registered DESC, sn.registration_index DESC 
                    LIMIT 50
                ";

                $stmt = $conn->prepare($sql);
                if (!empty($params)) {
                    $stmt->bind_param($types, ...$params);
                }
                $stmt->execute();
                $students_res = $stmt->get_result();

                if ($students_res->num_rows === 0):
                ?>
                    <tr><td colspan="7" style="text-align:center; color:var(--muted);">No matching students found in directory.</td></tr>
                <?php else:
                    while ($st = $students_res->fetch_assoc()):
                ?>
                    <tr>
                        <td><strong><?= sm_h($st['admission_no']) ?></strong></td>
                        <td><?= sm_h($st['name']) ?></td>
                        <td><?= sm_h($st['programme']) ?></td>
                        <td><?= sm_h($st['faculty_code'] ?: 'N/A') ?></td>
                        <td style="font-weight:700; color:<?= ($st['fee_bal'] ?? 0) > 0 ? 'var(--danger)' : 'var(--success)' ?>;">
                            KSh <?= number_format($st['fee_bal'] ?? 0) ?>
                        </td>
                        <td>
                            <span class="badge-status <?= $st['is_active'] ? 'badge-active' : 'badge-inactive' ?>">
                                <?= $st['is_active'] ? 'Active' : 'Inactive' ?>
                            </span>
                        </td>
                        <td style="text-align:right;">
                            <button class="btn-sys btn-primary" style="padding:6px 12px; font-size:11px;" onclick="viewStudentProfile('<?= sm_h($st['admission_no']) ?>')"><i class="fa-solid fa-eye"></i> View</button>
                            <button class="btn-sys btn-secondary" style="padding:6px 12px; font-size:11px;" onclick="editStudentModal('<?= sm_h($st['admission_no']) ?>')"><i class="fa-solid fa-pen-to-square"></i> Edit</button>
                            <button class="btn-sys <?= $st['is_active']?'btn-danger':'btn-success' ?>" style="padding:6px 12px; font-size:11px;" onclick="toggleStatus('<?= sm_h($st['admission_no']) ?>', <?= $st['is_active']?0:1 ?>)">
                                <?= $st['is_active'] ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </td>
                    </tr>
                <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($sub === 'bulk_import'): ?>
<!-- ==================================================================== -->
<!-- SUB 6: BULK IMPORT PLACEHOLDER                                     -->
<!-- ==================================================================== -->
<div class="card-panel">
    <div class="card-header">
        <div class="card-title"><i class="fa-solid fa-file-csv"></i> Bulk CSV Student Import Engine (Future Placeholder)</div>
    </div>
    <div style="text-align:center; padding: 40px 20px; background:#f8fafc; border-radius:12px; border:2px dashed var(--line);">
        <i class="fa-solid fa-cloud-arrow-up" style="font-size:50px; color:var(--blue); margin-bottom:15px;"></i>
        <h3 style="font-size:20px; font-weight:700; color:var(--ink); margin-bottom:10px;">Batch Import Student Records</h3>
        <p style="color:var(--muted); max-width:600px; margin:0 auto 20px; font-size:13px;">
            Upload CSV files containing bulk student admissions, initial fee balances, and default module selections.
        </p>
        <button type="button" class="btn-sys btn-primary" onclick="Swal.fire('Bulk Import Feature', 'Bulk CSV import parser is configured as a future extension.', 'info')">
            <i class="fa-solid fa-download"></i> Download CSV Template Format
        </button>
    </div>
</div>
<?php endif; ?>

<!-- ==================================================================== -->
<!-- STUDENT PROFILE MODAL                                                -->
<!-- ==================================================================== -->
<div class="modal-backdrop" id="profileModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 style="font-size:16px; font-weight:700; color:var(--blue-dark);"><i class="fa-solid fa-address-card"></i> Student Full Profile Statement</h3>
            <button type="button" class="btn-sys btn-secondary" onclick="closeModal('profileModal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="modal-body" id="profileModalBody">
            <div style="text-align:center; padding:30px;"><i class="fa-solid fa-spinner fa-spin fa-2x" style="color:var(--blue);"></i> Loading Profile...</div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn-sys btn-secondary" onclick="printProfile()"><i class="fa-solid fa-print"></i> Print Statement</button>
            <button type="button" class="btn-sys btn-secondary" onclick="closeModal('profileModal')">Close</button>
        </div>
    </div>
</div>

<!-- ==================================================================== -->
<!-- EDIT STUDENT MODAL                                                   -->
<!-- ==================================================================== -->
<div class="modal-backdrop" id="editModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 style="font-size:16px; font-weight:700; color:var(--blue-dark);"><i class="fa-solid fa-user-pen"></i> Edit Student Parameters</h3>
            <button type="button" class="btn-sys btn-secondary" onclick="closeModal('editModal')"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="editStudentForm" onsubmit="event.preventDefault(); submitEditForm();">
            <div class="modal-body" id="editModalBody">
                <div style="text-align:center; padding:30px;"><i class="fa-solid fa-spinner fa-spin fa-2x" style="color:var(--blue);"></i> Loading Student Data...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-sys btn-secondary" onclick="closeModal('editModal')">Cancel</button>
                <button type="submit" class="btn-sys btn-success"><i class="fa-solid fa-floppy-disk"></i> Update Student</button>
            </div>
        </form>
    </div>
</div>

<script>
// Global Module State
let currentStep = 1;
let programmeFeePerModule = 0;
let availableModules = { core: [], electives: [] };

// Step Navigation
function switchStep(stepNum) {
    if (stepNum < 1 || stepNum > 4) return;
    
    // Hide all step sections
    for (let i = 1; i <= 4; i++) {
        const sec = document.getElementById(`formSection${i}`);
        const ind = document.getElementById(`stepIndicator${i}`);
        if (sec) sec.style.display = (i === stepNum) ? 'block' : 'none';
        if (ind) {
            ind.classList.remove('active');
            if (i < stepNum) ind.classList.add('completed');
            if (i === stepNum) ind.classList.add('active');
        }
    }
    currentStep = stepNum;
}

function nextStep(stepNum) {
    if (stepNum === 2) {
        const adm = document.getElementById('admNoInput').value.trim();
        const name = document.querySelector('input[name="name"]').value.trim();
        if (!adm || !name) {
            Swal.fire('Validation Warning', 'Please fill in mandatory personal information (Admission No and Name).', 'warning');
            return;
        }
    }
    switchStep(stepNum);
}

// Cascading AJAX: School -> Departments
function loadDepartments() {
    const schoolCode = document.getElementById('schoolSelect').value;
    const deptSelect = document.getElementById('departmentSelect');
    deptSelect.innerHTML = '<option value="">-- Loading Departments... --</option>';

    if (!schoolCode) {
        deptSelect.innerHTML = '<option value="">-- Select Department --</option>';
        return;
    }

    const formData = new FormData();
    formData.append('action', 'get_departments');
    formData.append('faculty_code', schoolCode);

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                let options = '<option value="">-- Select Department --</option>';
                data.departments.forEach(d => {
                    options += `<option value="${d.dept_id}">${d.dept_name}</option>`;
                });
                deptSelect.innerHTML = options;
            }
        });
}

// Cascading AJAX: Department -> Programmes
function loadProgrammes() {
    const deptId = document.getElementById('departmentSelect').value;
    const schoolCode = document.getElementById('schoolSelect').value;
    const progSelect = document.getElementById('programmeSelect');
    progSelect.innerHTML = '<option value="">-- Loading Programmes... --</option>';

    const formData = new FormData();
    formData.append('action', 'get_programmes');
    formData.append('dept_id', deptId);
    formData.append('faculty_code', schoolCode);

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                let options = '<option value="">-- Select Programme --</option>';
                data.programmes.forEach(p => {
                    options += `<option value="${p.id}" data-name="${p.name}" data-fee="${p.fee_per_module}">${p.name} (${p.code})</option>`;
                });
                progSelect.innerHTML = options;
            }
        });
}

// Programme Selection Details
function loadProgrammeInfo() {
    const progSelect = document.getElementById('programmeSelect');
    const selectedOpt = progSelect.options[progSelect.selectedIndex];
    const progId = progSelect.value;

    if (!progId) return;

    const progName = selectedOpt.getAttribute('data-name');
    programmeFeePerModule = parseInt(selectedOpt.getAttribute('data-fee')) || 0;

    document.getElementById('programmeNameInput').value = progName;
    document.getElementById('summaryCostPerUnit').innerText = `KSh ${programmeFeePerModule.toLocaleString()}`;
    document.getElementById('costPerUnitInput').value = programmeFeePerModule;

    // Load programme options
    const formData = new FormData();
    formData.append('action', 'get_programme_info');
    formData.append('programme_id', progId);

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                const optSelect = document.getElementById('progOptionSelect');
                let opts = '<option value="">-- Standard / No Option --</option>';
                data.options.forEach(o => {
                    opts += `<option value="${o.code}">${o.name} (${o.code})</option>`;
                });
                optSelect.innerHTML = opts;
            }
        });

    loadModules();
}

// Load Modules for selected Programme & Semester
function loadModules() {
    const progId = document.getElementById('programmeSelect').value;
    const semester = document.getElementById('semesterSelect').value;
    const tbody = document.getElementById('modulesTableBody');

    if (!progId) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--muted);">Select Programme first to view units.</td></tr>';
        return;
    }

    tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;"><i class="fa-solid fa-spinner fa-spin"></i> Querying programme units...</td></tr>';

    const formData = new FormData();
    formData.append('action', 'get_modules');
    formData.append('programme_id', progId);
    formData.append('semester', semester);

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                availableModules = data;
                renderModulesTable();
            }
        });
}

function renderModulesTable() {
    const tbody = document.getElementById('modulesTableBody');
    let rows = '';

    if (availableModules.core.length === 0 && availableModules.electives.length === 0) {
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--muted);">No registered modules on offer for this programme.</td></tr>';
        calculateSummary();
        return;
    }

    // Render Core Units (Checked & Disabled)
    availableModules.core.forEach(m => {
        rows += `
            <tr style="background:#f0f9ff;">
                <td style="text-align:center;">
                    <input type="checkbox" name="selected_modules[]" value="${m.code}" checked onclick="return false;" style="width:18px; height:18px;">
                </td>
                <td><strong>${m.code}</strong></td>
                <td>${m.name}</td>
                <td><span class="badge-status badge-core">CORE</span></td>
                <td>Year ${m.year} / Sem ${m.semester}</td>
            </tr>
        `;
    });

    // Render Elective Units (Checkboxes)
    availableModules.electives.forEach(m => {
        rows += `
            <tr>
                <td style="text-align:center;">
                    <input type="checkbox" name="selected_modules[]" value="${m.code}" onchange="calculateSummary()" style="width:18px; height:18px;">
                </td>
                <td><strong>${m.code}</strong></td>
                <td>${m.name}</td>
                <td><span class="badge-status badge-elective">ELECTIVE</span></td>
                <td>Year ${m.year} / Sem ${m.semester}</td>
            </tr>
        `;
    });

    tbody.innerHTML = rows;
    calculateSummary();
}

// Real-Time Calculation Engine
function calculateSummary() {
    const selectedCheckboxes = document.querySelectorAll('input[name="selected_modules[]"]:checked');
    const unitCount = selectedCheckboxes.length;
    const openingBal = parseInt(document.getElementById('openingBalanceInput').value) || 0;

    const totalModuleCost = unitCount * programmeFeePerModule;
    const totalFeeBal = openingBal + totalModuleCost;

    document.getElementById('summaryUnitCount').innerText = unitCount;
    document.getElementById('summaryTotalModuleCost').innerText = `KSh ${totalModuleCost.toLocaleString()}`;
    document.getElementById('summaryTotalFeeBal').innerText = `KSh ${totalFeeBal.toLocaleString()}`;
}

// Submit Form Handler with DB Transaction
function submitStudentForm() {
    const form = document.getElementById('addStudentForm');
    const formData = new FormData(form);
    formData.append('action', 'save_student');

    Swal.fire({
        title: 'Register Student?',
        text: 'Saving will execute a transaction across student_new, student_fee_bal, and student_module.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#0ea5d9',
        confirmButtonText: 'Yes, Save Student'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.showLoading();
            fetch('student_management.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if (data.ok) {
                        Swal.fire({ icon: 'success', title: 'Student Registered!', html: data.message })
                            .then(() => { window.location.href = '?sub=view'; });
                    } else {
                        Swal.fire('Registration Error', data.message, 'error');
                    }
                })
                .catch(err => {
                    Swal.fire('Server Error', 'Failed to process student registration: ' + err, 'error');
                });
        }
    });
}

// View Student Profile
function viewStudentProfile(admNo) {
    const modal = document.getElementById('profileModal');
    const modalBody = document.getElementById('profileModalBody');
    modal.classList.add('show');
    modalBody.innerHTML = '<div style="text-align:center; padding:30px;"><i class="fa-solid fa-spinner fa-spin fa-2x"></i> Loading Profile...</div>';

    const formData = new FormData();
    formData.append('action', 'get_student_profile');
    formData.append('admission_no', admNo);

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                const st = data.student;
                const fb = data.fee_info || {};
                const history = data.modules_history || [];

                let historyHtml = '';
                if (history.length === 0) {
                    historyHtml = '<tr><td colspan="4" style="text-align:center; color:var(--muted);">No semester module records found.</td></tr>';
                } else {
                    history.forEach(h => {
                        historyHtml += `
                            <tr>
                                <td><strong>${h.semester}</strong></td>
                                <td>${h.module_registered || 'None'}</td>
                                <td>KSh ${(parseInt(h.module_cost)||0).toLocaleString()}</td>
                                <td>KSh ${(parseInt(h.fee_bal)||0).toLocaleString()}</td>
                            </tr>
                        `;
                    });
                }

                modalBody.innerHTML = `
                    <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid var(--line); padding-bottom:15px; margin-bottom:20px;">
                        <div>
                            <h2 style="font-size:22px; color:var(--ink); font-weight:800;">${st.name || 'N/A'}</h2>
                            <p style="color:var(--blue-dark); font-weight:700;">Admission No: ${st.admission_no}</p>
                        </div>
                        <span class="badge-status ${st.is_active == 1 ? 'badge-active' : 'badge-inactive'}" style="font-size:13px; padding:8px 16px;">
                            ${st.is_active == 1 ? 'Active Student' : 'Inactive'}
                        </span>
                    </div>

                    <div class="form-grid-3" style="margin-bottom:20px;">
                        <div style="background:#f8fafc; padding:12px; border-radius:8px; border:1px solid var(--line);">
                            <span style="font-size:11px; font-weight:700; color:var(--muted); text-transform:uppercase; display:block;">Programme</span>
                            <strong>${st.programme || 'N/A'}</strong>
                        </div>
                        <div style="background:#f8fafc; padding:12px; border-radius:8px; border:1px solid var(--line);">
                            <span style="font-size:11px; font-weight:700; color:var(--muted); text-transform:uppercase; display:block;">School / Faculty</span>
                            <strong>${st.school_name || st.faculty_code || 'Maseno eCampus'}</strong>
                        </div>
                        <div style="background:#f8fafc; padding:12px; border-radius:8px; border:1px solid var(--line);">
                            <span style="font-size:11px; font-weight:700; color:var(--muted); text-transform:uppercase; display:block;">Current Fee Balance</span>
                            <strong style="font-size:16px; color:var(--danger);">KSh ${(parseInt(fb.fee_bal)||0).toLocaleString()}</strong>
                        </div>
                    </div>

                    <div class="form-grid-3" style="margin-bottom:25px;">
                        <div><strong>ID / Passport:</strong> ${st.id_passport || 'N/A'}</div>
                        <div><strong>Telephone:</strong> ${st.telephone || 'N/A'}</div>
                        <div><strong>Personal Email:</strong> ${st.personal_email || 'N/A'}</div>
                        <div><strong>Inst Email:</strong> ${st.institutional_email || 'N/A'}</div>
                        <div><strong>City/Country:</strong> ${st.city_country || 'N/A'}</div>
                        <div><strong>Registration Date:</strong> ${st.date_registered || 'N/A'}</div>
                    </div>

                    <h4 style="font-size:15px; font-weight:700; color:var(--blue-dark); margin-bottom:10px;"><i class="fa-solid fa-history"></i> Semester Module Registration History</h4>
                    <div class="table-responsive">
                        <table class="table-custom">
                            <thead>
                                <tr>
                                    <th>Semester</th>
                                    <th>Registered Modules</th>
                                    <th>Module Cost</th>
                                    <th>Fee Balance</th>
                                </tr>
                            </thead>
                            <tbody>${historyHtml}</tbody>
                        </table>
                    </div>
                `;
            }
        });
}

// Edit Student Modal
function editStudentModal(admNo) {
    const modal = document.getElementById('editModal');
    const modalBody = document.getElementById('editModalBody');
    modal.classList.add('show');
    modalBody.innerHTML = '<div style="text-align:center; padding:30px;"><i class="fa-solid fa-spinner fa-spin fa-2x"></i> Loading Student Data...</div>';

    const formData = new FormData();
    formData.append('action', 'get_student_profile');
    formData.append('admission_no', admNo);

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                const st = data.student;
                const fb = data.fee_info || {};

                modalBody.innerHTML = `
                    <input type="hidden" name="admission_no" value="${st.admission_no}">
                    <div class="form-grid-2" style="margin-bottom:15px;">
                        <div class="form-group">
                            <label>Admission No (Read-only)</label>
                            <input type="text" value="${st.admission_no}" class="form-control" readonly>
                        </div>
                        <div class="form-group">
                            <label>Student Full Name</label>
                            <input type="text" name="name" value="${st.name||''}" required class="form-control">
                        </div>
                    </div>

                    <div class="form-grid-3" style="margin-bottom:15px;">
                        <div class="form-group">
                            <label>Gender</label>
                            <select name="gender" class="form-select">
                                <option value="Male" ${st.gender==='Male'?'selected':''}>Male</option>
                                <option value="Female" ${st.gender==='Female'?'selected':''}>Female</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>ID / Passport</label>
                            <input type="text" name="id_passport" value="${st.id_passport||''}" class="form-control">
                        </div>
                        <div class="form-group">
                            <label>Telephone</label>
                            <input type="text" name="telephone" value="${st.telephone||''}" class="form-control">
                        </div>
                    </div>

                    <div class="form-grid-2" style="margin-bottom:15px;">
                        <div class="form-group">
                            <label>Personal Email</label>
                            <input type="email" name="personal_email" value="${st.personal_email||''}" class="form-control">
                        </div>
                        <div class="form-group">
                            <label>Institutional Email</label>
                            <input type="email" name="institutional_email" value="${st.institutional_email||''}" class="form-control">
                        </div>
                    </div>

                    <div class="form-grid-3" style="margin-bottom:15px;">
                        <div class="form-group">
                            <label>Fee Balance (KSh)</label>
                            <input type="number" name="fee_bal" value="${fb.fee_bal||0}" class="form-control">
                        </div>
                        <div class="form-group">
                            <label>Commitment Date</label>
                            <input type="text" name="commitment_to_pay_date" value="${fb.commitment_to_pay_date||'28-02-2014'}" class="form-control">
                        </div>
                        <div class="form-group">
                            <label>Cleared To Register</label>
                            <select name="cleared_to_register" class="form-select">
                                <option value="1" ${fb.cleared_to_register==1?'selected':''}>Yes</option>
                                <option value="0" ${fb.cleared_to_register==0?'selected':''}>No</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-grid-2" style="margin-bottom:15px;">
                        <div class="form-group">
                            <label>Status</label>
                            <select name="is_active" class="form-select">
                                <option value="1" ${st.is_active==1?'selected':''}>Active</option>
                                <option value="0" ${st.is_active==0?'selected':''}>Inactive</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Reason if Inactive</label>
                            <input type="text" name="reason_not_active" value="${st.reason_not_active||''}" class="form-control">
                        </div>
                    </div>
                `;
            }
        });
}

function submitEditForm() {
    const form = document.getElementById('editStudentForm');
    const formData = new FormData(form);
    formData.append('action', 'update_student');

    fetch('student_management.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            if (data.ok) {
                Swal.fire('Updated!', data.message, 'success').then(() => { window.location.reload(); });
            } else {
                Swal.fire('Error', data.message, 'error');
            }
        });
}

// Toggle Active / Inactive Status
function toggleStatus(admNo, newStatus) {
    Swal.fire({
        title: newStatus === 1 ? 'Activate Student?' : 'Deactivate Student?',
        text: `Change active status for admission number ${admNo}`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, Change Status'
    }).then((result) => {
        if (result.isConfirmed) {
            const formData = new FormData();
            formData.append('action', 'toggle_status');
            formData.append('admission_no', admNo);
            formData.append('status', newStatus);

            fetch('student_management.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if (data.ok) {
                        Swal.fire('Updated!', data.message, 'success').then(() => window.location.reload());
                    }
                });
        }
    });
}

function closeModal(modalId) {
    document.getElementById(modalId).classList.remove('show');
}

function printProfile() {
    window.print();
}
</script>
</body>
</html>
