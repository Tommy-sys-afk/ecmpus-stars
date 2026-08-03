<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

session_start();
require_once 'session_timeout.php';
require 'db.php';

function normalize_login_phone($phone) {
    $phone = preg_replace('/\D+/', '', (string)$phone);
    if (strpos($phone, '254') === 0) {
        $phone = substr($phone, 3);
    }
    if (strpos($phone, '0') === 0) {
        $phone = substr($phone, 1);
    }
    return $phone;
}

/* ==========================================================================
   1. LOGIN INPUT HANDLING
   ========================================================================== */
$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');

if (empty($username) || empty($password)) {
    $_SESSION['error'] = "Enter username and password.";
    header("Location: login.php");
    exit();
}

/* ==========================================================================
   2. DATABASE ADMIN VERIFICATION
   ========================================================================== */
$stmt = $conn->prepare("
    SELECT * FROM admin 
    WHERE username = ? 
    AND password = ? 
    AND allowed = 1 
    LIMIT 1
");

$stmt->bind_param("ss", $username, $password);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();

if ($admin) {

    /* --- BASIC ACTIVE STATUS CHECK --- */
    // If they are active (like ID 1, 2, 3, 4, 5, 6, 7, 9...), they pass. 
    // Nelson ID 8 has a 0 here, so he will be blocked completely.
    if ((int)$admin['is_active_staff'] !== 1) {
        $_SESSION['error'] = "Access Denied: This account is currently inactive.";
        header("Location: login.php");
        exit();
    }

    /* --- INITIALIZE SESSION STORAGE --- */
    $_SESSION['user_type']        = 'admin';
    $_SESSION['admin_logged_in']  = true;
    $_SESSION['admin_id']         = (int)$admin['id'];
    $_SESSION['admin_name']       = $admin['name'];
    $_SESSION['admin_username']   = strtolower(trim($admin['username']));
    $_SESSION['designation']      = $admin['designation'];
    
    $admin_id = (int)$admin['id'];

    /* ==========================================================================
       3. SYSTEM ROLE & ACTION LAYER (DYNAMIC LOGIC BASED ON YOUR DB)
       ========================================================================== */

    // 🔑 SYSTEM AUTHORITY: Only Sally (ID 6) and Nelson (ID 7) run the core settings engines
    $_SESSION['can_manage_registration'] = in_array($admin_id, [6, 7]);


    // 💰 FEE EDITS: Restricted strictly to Nelson (ID 7) and Richard the Finance Officer (ID 4)
    $_SESSION['can_edit_fees'] = in_array($admin_id, [4, 7]);


    // 👁️ FEE VIEWING ONLY: Richard (ID 4), Nelson (ID 7), Sally (ID 6), or any admin flagged with financial access rights
    $_SESSION['can_view_fees'] = (
        $admin_id === 4 || 
        $admin_id === 7 || 
        $admin_id === 6 || 
        (int)$admin['access_rights'] === 1 ||
        (int)$admin['access_to_fee_info'] === 1
    );

    /* All other active staff IDs (like ID 1 - Phelix, ID 9 - Michael, etc.) 
       will successfully log in here but will fail the true checks above. 
       They can look around the dashboard view screens but cannot execute actions!
    */

    $designation_normalized = strtolower(trim($admin['designation'] ?? ''));
    if (strpos($designation_normalized, 'lecturer') !== false || strpos($designation_normalized, 'facilitator') !== false) {
        mark_session_active();
        header("Location: lecturer_dashboard.php");
        exit();
    }

    mark_session_active();
    header("Location: admin_dashboard.php");
    exit();
}

/* ==========================================================================
   4. LECTURER / FACILITATOR LOGIN
   ========================================================================== */
$facilitator_table = null;
foreach (['course_facilitors', 'course_facilitators'] as $candidate_table) {
    $table_check = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $table_check->bind_param("s", $candidate_table);
    $table_check->execute();
    if (intval($table_check->get_result()->fetch_assoc()['total'] ?? 0) > 0) {
        $facilitator_table = $candidate_table;
        break;
    }
}

if ($facilitator_table) {
    $normalize_phone = function($phone) {
        $phone = preg_replace('/\D+/', '', (string)$phone);
        if (strpos($phone, '254') === 0) {
            $phone = substr($phone, 3);
        }
        if (strpos($phone, '0') === 0) {
            $phone = substr($phone, 1);
        }
        return $phone;
    };

    $lecturer_stmt = $conn->prepare("
        SELECT
            MIN(id) AS lecturer_id,
            facilitator_name,
            facilitator_email,
            facilitator_phone_number
        FROM `$facilitator_table`
        WHERE LOWER(TRIM(facilitator_email)) = LOWER(TRIM(?))
        GROUP BY facilitator_name, facilitator_email, facilitator_phone_number
        LIMIT 1
    ");
    $lecturer_stmt->bind_param("s", $username);
    $lecturer_stmt->execute();
    $lecturer = $lecturer_stmt->get_result()->fetch_assoc();

    if ($lecturer && $normalize_phone($lecturer['facilitator_phone_number']) === $normalize_phone($password)) {
        $_SESSION['user_type'] = 'lecturer';
        $_SESSION['lecturer_logged_in'] = true;
        $_SESSION['lecturer_id'] = (int)$lecturer['lecturer_id'];
        $_SESSION['lecturer_name'] = $lecturer['facilitator_name'];
        $_SESSION['lecturer_email'] = strtolower(trim($lecturer['facilitator_email']));
        $_SESSION['lecturer_phone'] = trim($lecturer['facilitator_phone_number']);
        $_SESSION['designation'] = 'lecturer';

        mark_session_active();
        header("Location: lecturer_dashboard.php");
        exit();
    }
}

/* ==========================================================================
   5. HOD LOGIN
   ========================================================================== */
$hod_table_check = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hods'");
$hod_table_check->execute();
$hod_table_exists = intval($hod_table_check->get_result()->fetch_assoc()['total'] ?? 0) > 0;

if ($hod_table_exists) {
    $normalize_phone = function($phone) {
        $phone = preg_replace('/\D+/', '', (string)$phone);
        if (strpos($phone, '254') === 0) {
            $phone = substr($phone, 3);
        }
        if (strpos($phone, '0') === 0) {
            $phone = substr($phone, 1);
        }
        return $phone;
    };

    $hod_stmt = $conn->prepare("
        SELECT
            h.*,
            COALESCE(d.dept_name, CONCAT('Department ', h.dept_id)) AS dept_name
        FROM hods h
        LEFT JOIN departments d ON d.dept_id = h.dept_id
        WHERE h.status = 1
          AND (
              LOWER(TRIM(COALESCE(h.email, ''))) = LOWER(TRIM(?))
              OR LOWER(TRIM(h.hod_name)) = LOWER(TRIM(?))
              OR CAST(h.hod_id AS CHAR) = ?
          )
        LIMIT 1
    ");
    $hod_stmt->bind_param("sss", $username, $username, $username);
    $hod_stmt->execute();
    $hod = $hod_stmt->get_result()->fetch_assoc();

    $phone_matches = $hod && !empty($hod['phone_no']) && $normalize_phone($hod['phone_no']) === $normalize_phone($password);
    $id_matches = $hod && (string)$hod['hod_id'] === $password;

    if ($hod && ($phone_matches || $id_matches)) {
        $_SESSION['user_type'] = 'hod';
        $_SESSION['hod_logged_in'] = true;
        $_SESSION['hod_id'] = (int)$hod['hod_id'];
        $_SESSION['hod_name'] = $hod['hod_name'];
        $_SESSION['hod_email'] = strtolower(trim($hod['email'] ?? ''));
        $_SESSION['hod_phone'] = trim($hod['phone_no'] ?? '');
        $_SESSION['hod_dept_id'] = (int)$hod['dept_id'];
        $_SESSION['hod_dept_name'] = $hod['dept_name'];
        $_SESSION['designation'] = 'hod';

        mark_session_active();
        header("Location: hod_dashboard.php");
        exit();
    }
}

/* ==========================================================================
   6. STUDENT BACKUP ROUTE
   ========================================================================== */
$stmt = $conn->prepare("
    SELECT * FROM student_new 
    WHERE admission_no = ? 
    LIMIT 1
");

$stmt->bind_param("s", $username);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();

$student_phone_columns = [
    'phone',
    'phone_no',
    'phone_number',
    'mobile',
    'mobile_no',
    'mobile_number',
    'telephone',
    'tel_no',
    'contact',
    'contact_no',
    'student_phone',
    'student_phone_number'
];

$student_phone_password_matches = false;

foreach ($student_phone_columns as $column_name) {
    if (
        isset($student[$column_name]) &&
        normalize_login_phone($student[$column_name]) !== '' &&
        normalize_login_phone($student[$column_name]) === normalize_login_phone($password)
    ) {
        $student_phone_password_matches = true;
        break;
    }
}

$student_id_password_matches = $student && (string)$student['id_passport'] === $password;

if ($student && ($student_id_password_matches || $student_phone_password_matches)) {
    $_SESSION['user_type']    = 'student';
    $_SESSION['admission_no'] = $student['admission_no'];
    $_SESSION['programme_id'] = $student['programme_id'];
    $_SESSION['student_name'] = $student['name'];

    mark_session_active();
    header("Location: modules.php");
    exit();
}

/* --- BAD CREDENTIALS RUNTIME FALLBACK --- */
$_SESSION['error'] = "Invalid username or password.";
header("Location: login.php");
exit();
?>
